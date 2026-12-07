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

    public function test_only_one_theme_switcher_is_rendered_inside_the_profile_menu(): void
    {
        $content = $this->get('/dashboard')->getContent();

        $this->assertSame(1, substr_count($content, 'fi-theme-switcher"'));
        $this->assertSame(3, substr_count($content, 'fi-theme-switcher-btn'));
    }
}
