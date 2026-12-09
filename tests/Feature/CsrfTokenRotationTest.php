<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CsrfTokenRotationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rotated_cookie_allows_raffle_settings_after_login(): void
    {
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $user = User::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => bcrypt('password')]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'Evento', 'event_date' => '2026-12-01', 'status' => 'active']);

        $loginPage = $this->get('/login')->assertOk();
        $oldToken = $loginPage->getCookie('XSRF-TOKEN')->getValue();
        $this->withCookie(config('session.cookie'), $loginPage->getCookie(config('session.cookie'))->getValue());
        $login = $this->post('/login', ['email' => $user->email, 'password' => 'password'], [
            'X-XSRF-TOKEN' => $loginPage->getCookie('XSRF-TOKEN', false)->getValue(),
        ])->assertRedirect('/dashboard');

        $this->withCookie(config('session.cookie'), $login->getCookie(config('session.cookie'))->getValue());
        $newToken = $login->getCookie('XSRF-TOKEN')->getValue();
        $this->assertNotSame($oldToken, $newToken);
        $headers = ['X-XSRF-TOKEN' => $login->getCookie('XSRF-TOKEN', false)->getValue()];
        $payload = [
            'title' => 'Gran Sorteo',
            'primary_color' => '#112233',
            'prize_color' => '#445566',
            'accent_color' => '#778899',
            'sound_enabled' => 0,
            'confetti_enabled' => 1,
            'confetti_style' => 'fireworks',
            'confetti_colors' => ['#ff0000'],
            'confetti_duration' => 8,
        ];

        $url = route('events.raffle.settings.update', $event);
        $this->post($url, $payload, $headers + ['X-CSRF-TOKEN' => $oldToken])->assertStatus(419);
        $this->post($url, $payload, ['X-XSRF-TOKEN' => 'invalid'])->assertStatus(419);
        $this->post($url, $payload, $headers)->assertRedirect(route('events.raffle.settings.edit', $event));
        $this->assertSame('Gran Sorteo', $event->fresh()->raffle_settings['title']);
    }
}
