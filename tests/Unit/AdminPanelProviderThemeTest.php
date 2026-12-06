<?php

namespace Tests\Unit;

use App\Providers\Filament\AdminPanelProvider;
use Filament\Enums\ThemeMode;
use Filament\Panel;
use Tests\TestCase;

class AdminPanelProviderThemeTest extends TestCase
{
    private function buildPanel(): Panel
    {
        return (new AdminPanelProvider($this->app))->panel(Panel::make());
    }

    public function test_panel_dark_mode_is_enabled_and_not_forced(): void
    {
        $panel = $this->buildPanel();

        $this->assertTrue($panel->hasDarkMode());
        $this->assertFalse($panel->isDarkModeForced());
    }

    public function test_panel_theme_switcher_is_enabled(): void
    {
        $panel = $this->buildPanel();

        $this->assertTrue($panel->hasThemeSwitcher());
    }

    public function test_panel_default_theme_mode_is_system(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame(ThemeMode::System, $panel->getDefaultThemeMode());
    }
}
