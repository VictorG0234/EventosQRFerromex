<?php

namespace App\Services;

use App\Mail\GuestInvitationMail;
use App\Models\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class BulkInvitationService
{
    public function canSend(): bool
    {
        $mailer = config('mail.default');
        $transport = config("mail.mailers.{$mailer}.transport");

        return in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'mailgun', 'postmark'], true);
    }

    public function resetFailed(Event $event): int
    {
        return DB::table('bulk_invitation_attempts')
            ->where('status', 'failed')
            ->whereIn('guest_id', $event->guests()->select('id'))
            ->delete();
    }

    public function summary(Event $event): array
    {
        $guests = DB::table('guests')
            ->leftJoin('bulk_invitation_attempts as attempts', 'attempts.guest_id', '=', 'guests.id')
            ->where('guests.event_id', $event->id);

        $counts = (clone $guests)->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN guests.email_sent = 1 THEN 1 ELSE 0 END) as sent,
            SUM(CASE WHEN guests.email_sent = 0 AND guests.correo IS NOT NULL AND TRIM(guests.correo) <> '' AND attempts.guest_id IS NULL THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN guests.email_sent = 0 AND attempts.status = 'failed' THEN 1 ELSE 0 END) as failed,
            SUM(CASE WHEN guests.email_sent = 0 AND attempts.status IN ('processing', 'uncertain') THEN 1 ELSE 0 END) as uncertain,
            SUM(CASE WHEN guests.email_sent = 0 AND (guests.correo IS NULL OR TRIM(guests.correo) = '') AND attempts.guest_id IS NULL THEN 1 ELSE 0 END) as without_email
        ")->first();

        $needsReview = (clone $guests)
            ->where('guests.email_sent', false)
            ->whereIn('attempts.status', ['failed', 'processing', 'uncertain'])
            ->orderBy('guests.id')
            ->limit(100)
            ->get(['guests.numero_empleado', 'guests.nombre_completo', 'attempts.status', 'attempts.error_code']);

        return [
            'total' => (int) $counts->total,
            'sent' => (int) $counts->sent,
            'pending' => (int) $counts->pending,
            'failed' => (int) $counts->failed,
            'uncertain' => (int) $counts->uncertain,
            'without_email' => (int) $counts->without_email,
            'needs_review' => $needsReview,
            'can_send' => $this->canSend(),
        ];
    }

    public function processNext(Event $event): string
    {
        $guest = DB::transaction(function () use ($event) {
            $guest = $event->guests()
                ->where('email_sent', false)
                ->whereNotNull('correo')
                ->whereRaw("TRIM(correo) <> ''")
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')->from('bulk_invitation_attempts')
                        ->whereColumn('bulk_invitation_attempts.guest_id', 'guests.id');
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($guest) {
                DB::table('bulk_invitation_attempts')->insert([
                    'guest_id' => $guest->id,
                    'status' => 'processing',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $guest;
        });

        if (!$guest) {
            return 'complete';
        }

        $errorCode = !filter_var($guest->correo, FILTER_VALIDATE_EMAIL)
            ? 'invalid_email'
            : ((!$guest->qr_code_path || !Storage::disk('public')->exists($guest->qr_code_path)) ? 'missing_qr' : null);

        if ($errorCode) {
            DB::table('bulk_invitation_attempts')->where('guest_id', $guest->id)
                ->update(['status' => 'failed', 'error_code' => $errorCode, 'updated_at' => now()]);

            return 'failed';
        }

        try {
            $sent = Mail::to($guest->correo)->send(new GuestInvitationMail($guest, $event));
            if ($sent === null) {
                throw new RuntimeException('El transporte de correo no confirmó el procesamiento del mensaje.');
            }
        } catch (Throwable $exception) {
            report($exception);
            DB::table('bulk_invitation_attempts')->where('guest_id', $guest->id)
                ->update(['status' => 'uncertain', 'updated_at' => now()]);

            return 'uncertain';
        }

        DB::transaction(function () use ($guest) {
            $guest->update(['email_sent' => true]);
            DB::table('bulk_invitation_attempts')->where('guest_id', $guest->id)
                ->update(['status' => 'sent', 'updated_at' => now()]);
        });

        return 'sent';
    }
}
