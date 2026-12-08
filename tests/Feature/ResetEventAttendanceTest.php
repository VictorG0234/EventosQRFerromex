<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Prize;
use App\Models\RaffleEntry;
use App\Models\RaffleLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetEventAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $email): User
    {
        return User::create(['name' => 'Organizador', 'email' => $email, 'password' => bcrypt('password')]);
    }

    private function fixture(User $owner, string $suffix): array
    {
        $event = Event::create([
            'user_id' => $owner->id,
            'name' => "Evento {$suffix}",
            'event_date' => '2026-12-01',
        ]);
        $guest = Guest::create([
            'event_id' => $event->id,
            'compania' => 'FERROMEX',
            'numero_empleado' => $suffix,
            'nombre_completo' => 'Invitado',
            'puesto' => 'Analista',
            'localidad' => 'CDMX',
        ]);
        $attendance = Attendance::create([
            'event_id' => $event->id,
            'guest_id' => $guest->id,
            'scanned_at' => now(),
            'scan_count' => 2,
        ]);
        $prize = Prize::create(['event_id' => $event->id, 'name' => 'Premio', 'stock' => 0, 'active' => true]);
        $entry = RaffleEntry::create([
            'event_id' => $event->id,
            'guest_id' => $guest->id,
            'prize_id' => $prize->id,
            'status' => 'won',
            'participated_at' => now(),
            'drawn_at' => now(),
        ]);
        $log = RaffleLog::create([
            'event_id' => $event->id,
            'user_id' => $owner->id,
            'guest_id' => $guest->id,
            'prize_id' => $prize->id,
            'raffle_type' => 'public',
            'confirmed' => true,
        ]);

        return [$event, $guest, $attendance, $prize, $entry, $log];
    }

    public function test_reset_only_removes_attendance_for_the_selected_event(): void
    {
        $owner = $this->user('owner@example.com');
        [$event, $guest, $attendance, $prize, $entry, $log] = $this->fixture($owner, '1');
        [$otherEvent, , $otherAttendance] = $this->fixture($owner, '2');

        $this->actingAs($owner)->from(route('events.guests.index', $event))
            ->post(route('events.guests.reset-attendance', $event), ['confirmed' => true])
            ->assertRedirect(route('events.guests.index', $event))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('attendances', ['id' => $attendance->id]);
        $this->assertDatabaseHas('attendances', ['id' => $otherAttendance->id, 'event_id' => $otherEvent->id]);
        $this->assertDatabaseHas('guests', ['id' => $guest->id]);
        $this->assertDatabaseHas('prizes', ['id' => $prize->id, 'stock' => 0]);
        $this->assertDatabaseHas('raffle_entries', ['id' => $entry->id, 'status' => 'won']);
        $this->assertDatabaseHas('raffle_logs', ['id' => $log->id]);

        $this->post(route('events.guests.reset-attendance', $event), ['confirmed' => true])
            ->assertSessionHas('success');
    }

    public function test_reset_requires_confirmation_and_event_ownership(): void
    {
        $owner = $this->user('owner@example.com');
        [$event, , $attendance] = $this->fixture($owner, '1');

        $this->actingAs($owner)->post(route('events.guests.reset-attendance', $event))
            ->assertSessionHasErrors('confirmed');
        $this->actingAs($this->user('other@example.com'))
            ->post(route('events.guests.reset-attendance', $event), ['confirmed' => true])
            ->assertForbidden();
        $this->assertDatabaseHas('attendances', ['id' => $attendance->id]);
    }

    public function test_database_failure_is_reported_without_claiming_success(): void
    {
        $owner = $this->user('owner@example.com');
        [$event, , $attendance] = $this->fixture($owner, '1');
        DB::statement("CREATE TRIGGER fail_attendance_delete BEFORE DELETE ON attendances BEGIN SELECT RAISE(FAIL, 'test failure'); END");

        $this->actingAs($owner)->post(route('events.guests.reset-attendance', $event), ['confirmed' => true])
            ->assertSessionHas('error')
            ->assertSessionMissing('success');
        $this->assertDatabaseHas('attendances', ['id' => $attendance->id]);
    }
}
