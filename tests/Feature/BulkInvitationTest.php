<?php

namespace Tests\Feature;

use App\Mail\GuestInvitationMail;
use App\Models\Event;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class BulkInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'smtp']);
    }

    private function eventAndOwner(string $suffix = ''): array
    {
        $user = User::create(['name' => 'Owner', 'email' => "owner{$suffix}@example.com", 'password' => bcrypt('password')]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'Evento', 'event_date' => '2026-12-01']);

        return [$event, $user];
    }

    private function guest(Event $event, string $number, array $attributes = []): Guest
    {
        return Guest::create(array_merge([
            'event_id' => $event->id,
            'compania' => 'GMXT',
            'numero_empleado' => $number,
            'nombre_completo' => 'Invitado de prueba',
            'correo' => "guest{$number}@example.com",
            'puesto' => 'Analista',
            'localidad' => 'Ciudad',
            'qr_code_path' => 'qr/test.png',
        ], $attributes));
    }

    public function test_processes_one_pending_guest_and_does_not_resend(): void
    {
        Storage::fake('public')->put('qr/test.png', 'test');
        [$event, $owner] = $this->eventAndOwner();
        $alreadySent = $this->guest($event, '1', ['email_sent' => true]);
        $pending = $this->guest($event, '2');
        [$otherEvent] = $this->eventAndOwner('2');
        $other = $this->guest($otherEvent, '3');

        $mail = Mockery::mock();
        $mail->shouldReceive('send')->once()
            ->with(Mockery::type(GuestInvitationMail::class))
            ->andReturn(new \stdClass());
        Mail::shouldReceive('to')->once()->with($pending->correo)->andReturn($mail);

        $url = route('events.emails.bulk-welcome', $event);
        $this->actingAs($owner)->postJson($url, ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('result', 'sent')
            ->assertJsonPath('summary.sent', 2)->assertJsonPath('summary.pending', 0);
        $this->postJson($url, ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('result', 'complete');

        $this->assertTrue($pending->fresh()->email_sent);
        $this->assertTrue($alreadySent->fresh()->email_sent);
        $this->assertFalse($other->fresh()->email_sent);
        $this->assertDatabaseHas('bulk_invitation_attempts', ['guest_id' => $pending->id, 'status' => 'sent']);
    }

    public function test_invitation_with_qr_is_built_and_processed_without_external_mail(): void
    {
        Storage::fake('public');
        [$event, $owner] = $this->eventAndOwner();
        $image = UploadedFile::fake()->image('invitation.png', 714, 1179)->store('test', 'public');
        $qr = UploadedFile::fake()->image('qr.png', 300, 300)->store('test', 'public');
        $event->update(['invitation_settings' => ['image_path' => $image]]);
        $guest = $this->guest($event, '1', ['qr_code_path' => $qr]);
        $transport = new ArrayTransport();
        Mail::extend('smtp', fn () => $transport);
        config(['mail.from.address' => 'sender@example.com']);

        $this->actingAs($owner)->postJson(route('events.emails.bulk-welcome', $event), ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('result', 'sent');

        $this->assertCount(1, $transport->messages());
        $message = $transport->messages()->first()->getOriginalMessage();
        $this->assertCount(1, $message->getAttachments());
        $this->assertTrue($guest->fresh()->email_sent);
    }

    public function test_unconfirmed_delivery_is_not_resent_even_after_an_interrupted_request(): void
    {
        Storage::fake('public')->put('qr/test.png', 'test');
        [$event, $owner] = $this->eventAndOwner();
        $guest = $this->guest($event, '1');
        $mail = Mockery::mock();
        $mail->shouldReceive('send')->once()->andThrow(new \RuntimeException('Transport failure'));
        Mail::shouldReceive('to')->once()->andReturn($mail);

        $url = route('events.emails.bulk-welcome', $event);
        $this->actingAs($owner)->postJson($url, ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('result', 'uncertain')
            ->assertJsonPath('summary.uncertain', 1);
        $this->postJson($url, ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('result', 'complete');
        $this->assertFalse($guest->fresh()->email_sent);

        DB::table('bulk_invitation_attempts')->where('guest_id', $guest->id)->update(['status' => 'processing']);
        $this->postJson(route('events.emails.bulk-welcome.reset-failed', $event), ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('uncertain', 1);
        $this->postJson($url, ['confirmation' => 'envio-masivo'])->assertJsonPath('result', 'complete');
    }

    public function test_invalid_email_and_missing_qr_can_be_retried_after_correction(): void
    {
        Storage::fake('public')->put('qr/test.png', 'test');
        [$event, $owner] = $this->eventAndOwner();
        $invalid = $this->guest($event, '1', ['correo' => 'invalid']);
        $missingQr = $this->guest($event, '2', ['qr_code_path' => null]);
        $url = route('events.emails.bulk-welcome', $event);
        $mail = Mockery::mock();
        $mail->shouldReceive('send')->twice()->andReturn(new \stdClass());
        Mail::shouldReceive('to')->twice()->andReturn($mail);

        $this->actingAs($owner)->postJson($url, ['confirmation' => 'envio-masivo'])
            ->assertJsonPath('result', 'failed')->assertJsonPath('summary.failed', 1);
        $this->postJson($url, ['confirmation' => 'envio-masivo'])
            ->assertJsonPath('result', 'failed')->assertJsonPath('summary.failed', 2);
        $this->assertDatabaseHas('bulk_invitation_attempts', ['guest_id' => $invalid->id, 'error_code' => 'invalid_email']);
        $this->assertDatabaseHas('bulk_invitation_attempts', ['guest_id' => $missingQr->id, 'error_code' => 'missing_qr']);

        $this->postJson(route('events.emails.bulk-welcome.reset-failed', $event), ['confirmation' => 'envio-masivo'])
            ->assertOk()->assertJsonPath('pending', 2)->assertJsonPath('failed', 0);
        $invalid->update(['correo' => 'fixed@example.com']);
        $missingQr->update(['qr_code_path' => 'qr/test.png']);
        $this->postJson($url, ['confirmation' => 'envio-masivo'])->assertJsonPath('result', 'sent');
        $this->postJson($url, ['confirmation' => 'envio-masivo'])->assertJsonPath('result', 'sent');
        $this->assertTrue($invalid->fresh()->email_sent);
        $this->assertTrue($missingQr->fresh()->email_sent);
    }

    public function test_authorization_and_confirmation_are_required(): void
    {
        [$event, $owner] = $this->eventAndOwner();
        [, $other] = $this->eventAndOwner('2');
        $guest = $this->guest($event, '1');
        Mail::shouldReceive('to')->never();

        $this->actingAs($owner)->postJson(route('events.emails.bulk-welcome', $event), [])
            ->assertUnprocessable();
        $this->actingAs($other)->postJson(route('events.emails.bulk-welcome', $event), ['confirmation' => 'envio-masivo'])
            ->assertForbidden();
        $this->getJson(route('events.emails.bulk-welcome.status', $event))->assertForbidden();
        $this->assertDatabaseMissing('bulk_invitation_attempts', ['guest_id' => $guest->id]);
    }

    public function test_non_delivery_mailer_does_not_mark_invitations_as_sent(): void
    {
        [$event, $owner] = $this->eventAndOwner();
        $guest = $this->guest($event, '1');
        config(['mail.default' => 'log']);
        Mail::shouldReceive('to')->never();

        $this->actingAs($owner)->getJson(route('events.emails.bulk-welcome.status', $event))
            ->assertOk()->assertJsonPath('can_send', false);
        $this->postJson(route('events.emails.bulk-welcome', $event), ['confirmation' => 'envio-masivo'])
            ->assertUnprocessable();
        $this->assertFalse($guest->fresh()->email_sent);
        $this->assertDatabaseMissing('bulk_invitation_attempts', ['guest_id' => $guest->id]);
    }
}
