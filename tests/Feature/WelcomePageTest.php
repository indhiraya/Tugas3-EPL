<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WelcomePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_sees_welcome_page(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Welcome to CafePOS');
    }

    public function test_authenticated_panel_user_is_redirected_away_from_welcome_page(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/');

        // Karakteristik lama: redirect ke '/dashboard' (bukan '/'), jadi bukan tautologi.
        $response->assertRedirect('http://localhost/dashboard');
    }
}
