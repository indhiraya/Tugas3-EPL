<?php

namespace Tests\Unit;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\HealthCheckResults;
use App\Filament\Widgets\CustomersChart;
use App\Filament\Widgets\LatestOrders;
use App\Filament\Widgets\OrdersChart;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Providers\Filament\AdminPanelProvider;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use ShuvroRoy\FilamentSpatieLaravelHealth\FilamentSpatieLaravelHealthPlugin;
use Tests\TestCase;

class AdminPanelProviderTest extends TestCase
{
    private function buildPanel(): Panel
    {
        return (new AdminPanelProvider($this->app))->panel(Panel::make());
    }

    public function test_panel_identity_and_core_settings(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame('admin', $panel->getId());
        $this->assertSame('', $panel->getPath());
        $this->assertTrue($panel->hasLogin());
        $this->assertTrue($panel->isDefault());
    }

    public function test_panel_discovers_clusters_resources_and_pages_from_expected_directories(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame([app_path('Filament/Clusters')], $panel->getClusterDirectories());
        $this->assertSame(['App\\Filament\\Clusters'], $panel->getClusterNamespaces());

        $this->assertSame([app_path('Filament/Resources')], $panel->getResourceDirectories());
        $this->assertSame(['App\\Filament\\Resources'], $panel->getResourceNamespaces());

        $this->assertSame([app_path('Filament/Pages')], $panel->getPageDirectories());
        $this->assertSame(['App\\Filament\\Pages'], $panel->getPageNamespaces());

        $this->assertSame([app_path('Filament/Widgets')], $panel->getWidgetDirectories());
        $this->assertSame(['App\\Filament\\Widgets'], $panel->getWidgetNamespaces());
    }

    public function test_panel_explicitly_registers_dashboard_page(): void
    {
        $panel = $this->buildPanel();

        $this->assertContains(Dashboard::class, $panel->getPages());
    }

    public function test_panel_widgets_are_exact_and_in_order(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame([
            AccountWidget::class,
            FilamentInfoWidget::class,
            StatsOverviewWidget::class,
            OrdersChart::class,
            CustomersChart::class,
            LatestOrders::class,
        ], array_values($panel->getWidgets()));
    }

    public function test_panel_navigation_groups_have_exact_labels_in_exact_order(): void
    {
        $panel = $this->buildPanel();

        $labels = array_map(
            fn ($group) => $group->getLabel(),
            $panel->getNavigationGroups(),
        );

        $this->assertSame([
            __('navigation.group.catalog'),
            __('navigation.group.transactions'),
            __('navigation.group.access_control'),
            __('navigation.group.settings'),
        ], $labels);
    }

    public function test_panel_middleware_stack_is_exact_and_in_order(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame([
            'panel:admin',
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            AuthenticateSession::class,
            ShareErrorsFromSession::class,
            VerifyCsrfToken::class,
            SubstituteBindings::class,
            DisableBladeIconComponents::class,
            DispatchServingFilamentEvent::class,
        ], $panel->getMiddleware());
    }

    public function test_panel_auth_middleware_is_exact_and_in_order(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame([
            Authenticate::class,
        ], $panel->getAuthMiddleware());
    }

    public function test_panel_colors_match_exactly(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame([
            'danger' => Color::Rose,
            'gray' => Color::Slate,
            'info' => Color::Blue,
            'primary' => Color::Indigo,
            'success' => Color::Emerald,
            'warning' => Color::Amber,
        ], $panel->getColors());
    }

    public function test_panel_appearance_settings(): void
    {
        $panel = $this->buildPanel();

        $this->assertTrue($panel->hasDatabaseNotifications());
        $this->assertSame(asset('favicon/favicon.ico', app()->isProduction()), $panel->getFavicon());
        $this->assertSame('Poppins', $panel->getFontFamily());
    }

    public function test_panel_plugins_are_exact_and_in_order(): void
    {
        $panel = $this->buildPanel();

        $this->assertSame([
            'filament-shield',
            'filament-spatie-health',
        ], array_keys($panel->getPlugins()));

        $this->assertSame([
            FilamentShieldPlugin::class,
            FilamentSpatieLaravelHealthPlugin::class,
        ], array_map(fn ($plugin) => $plugin::class, array_values($panel->getPlugins())));

        $this->assertSame(
            HealthCheckResults::class,
            $panel->getPlugin('filament-spatie-health')->getPage(),
        );
    }

    public function test_panel_profile_and_behavior_settings(): void
    {
        $panel = $this->buildPanel();

        $this->assertTrue($panel->hasProfile());
        $this->assertSame(EditProfile::class, $panel->getProfilePage());
        $this->assertFalse($panel->isProfilePageSimple());
        $this->assertTrue($panel->isSidebarCollapsibleOnDesktop());
        $this->assertTrue($panel->hasSpaMode());
        $this->assertTrue($panel->hasUnsavedChangesAlerts());
    }
}
