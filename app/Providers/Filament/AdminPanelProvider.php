<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\HealthCheckResults;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use ShuvroRoy\FilamentSpatieLaravelHealth\FilamentSpatieLaravelHealthPlugin;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $panel = $this->configureIdentity($panel);
        $panel = $this->configureDiscovery($panel);
        $panel = $this->registerPagesAndWidgets($panel);
        $panel = $this->configureNavigation($panel);
        $panel = $this->configureMiddleware($panel);
        $panel = $this->configureColors($panel);
        $panel = $this->configureAppearance($panel);
        $panel = $this->registerPlugins($panel);

        return $this->configureBehavior($panel);
    }

    private function configureIdentity(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            ->login();
    }

    private function configureDiscovery(Panel $panel): Panel
    {
        return $panel
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages');
    }

    private function registerPagesAndWidgets(Panel $panel): Panel
    {
        return $panel
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ]);
    }

    private function configureNavigation(Panel $panel): Panel
    {
        return $panel->navigationGroups([
            NavigationGroup::make()
                ->label(__('navigation.group.catalog')),
            NavigationGroup::make()
                ->label(__('navigation.group.transactions')),
            NavigationGroup::make()
                ->label(__('navigation.group.access_control')),
            NavigationGroup::make()
                ->label(__('navigation.group.settings')),
        ]);
    }

    private function configureMiddleware(Panel $panel): Panel
    {
        return $panel
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    private function configureColors(Panel $panel): Panel
    {
        return $panel->colors([
            'danger' => Color::Rose,
            'gray' => Color::Slate,
            'info' => Color::Blue,
            'primary' => Color::Indigo,
            'success' => Color::Emerald,
            'warning' => Color::Amber,
        ]);
    }

    private function configureAppearance(Panel $panel): Panel
    {
        return $panel
            ->databaseNotifications()
            ->favicon(asset('favicon/favicon.ico', app()->isProduction()))
            ->font('Poppins')
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => Blade::render('<x-filament-panels::theme-switcher />'),
            );
    }

    private function registerPlugins(Panel $panel): Panel
    {
        return $panel->plugins([
            FilamentShieldPlugin::make(),
            FilamentSpatieLaravelHealthPlugin::make()
                ->usingPage(HealthCheckResults::class),
        ]);
    }

    private function configureBehavior(Panel $panel): Panel
    {
        return $panel
            ->profile(page: EditProfile::class, isSimple: false)
            ->sidebarCollapsibleOnDesktop()
            ->spa()
            ->unsavedChangesAlerts();
    }
}
