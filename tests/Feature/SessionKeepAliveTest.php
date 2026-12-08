<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionKeepAliveTest extends TestCase
{
    use RefreshDatabase;

    public function test_keepalive_requires_authentication_and_disables_caching(): void
    {
        $this->getJson(route('session.keepalive'))->assertUnauthorized();

        $user = User::create([
            'name' => 'Organizador',
            'email' => 'organizador@example.com',
            'password' => bcrypt('password'),
        ]);

        $this->actingAs($user)
            ->getJson(route('session.keepalive'))
            ->assertNoContent()
            ->assertHeader('Cache-Control', 'no-store, private');
    }
}
