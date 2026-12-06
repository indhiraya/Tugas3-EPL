<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelThemeSwitcherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');

        $user = User::factory()->create();

        $this->actingAs($user);
    }

    public function test_theme_switcher_is_rendered_a_second_time_outside_the_user_menu_dropdown(): void
    {
        $content = $this->get('/dashboard')->getContent();

        $this->assertSame(2, substr_count($content, 'fi-theme-switcher"'));
        $this->assertSame(6, substr_count($content, 'fi-theme-switcher-btn'));
    }
}
