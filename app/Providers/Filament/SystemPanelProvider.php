<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Pages\BackupRecovery;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\LiveData;
use App\Filament\Pages\Report;
use App\Support\Systems;
use Filament\Auth\Pages\EditProfile;
use Filament\Enums\DatabaseNotificationsPosition;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/** One Filament panel per system, at /{system}, signing in through HQ. */
abstract class SystemPanelProvider extends PanelProvider
{
    protected string $system;

    protected string $namespace;

    protected array $colour;

    public function register(): void
    {
        // A computer only shows the systems it runs.
        if (Systems::runsHere($this->system)) {
            parent::register();
        }
    }

    public function panel(Panel $panel): Panel
    {
        $ns = $this->namespace;

        return $panel
            ->id($this->system)
            ->profile($this->system === 'hq' ? EditProfile::class : null) // the others have no accounts of their own: HQ changes names and passwords
            ->path($this->system)
            ->authGuard($this->system)
            ->authPasswordBroker($this->system)
            ->brandName('AutoBattery · '.Systems::label($this->system))
            ->brandLogo(fn () => view('filament.brand', ['system' => $this->system]))
            ->brandLogoHeight('2.25rem')
            ->login(Login::class)
            ->colors(['primary' => $this->colour, 'gray' => Color::Slate, 'success' => Color::Emerald, 'warning' => Color::Amber,
                'danger' => Color::Rose, 'info' => Color::Sky])
            ->font('Inter')
            // Desktop first: light, full width, text that grows a little on big screens.
            ->darkMode(false)
            ->maxContentWidth(Width::Full)
            ->sidebarWidth('17rem')
            ->sidebarCollapsibleOnDesktop()
            ->breadcrumbs(false)
            ->spa()
            ->unsavedChangesAlerts()
            ->globalSearchKeyBindings(['ctrl+k', 'command+k'])
            // The bell with messages from this and the other systems (HQ has none). Checked every 30 seconds.
            ->databaseNotifications($this->system !== 'hq', position: DatabaseNotificationsPosition::Topbar)
            ->databaseNotificationsPolling('30s')
            ->navigationGroups(SystemNavigation::groups($this->system))
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => new HtmlString(view('filament.theme', ['colour' => Systems::colour($this->system)])->render()))
            ->discoverResources(in: app_path("Systems/$ns/Filament/Resources"), for: "App\\Systems\\$ns\\Filament\\Resources")
            ->discoverPages(in: app_path("Systems/$ns/Filament/Pages"), for: "App\\Systems\\$ns\\Filament\\Pages")
            ->pages([Dashboard::class, LiveData::class, Report::class, BackupRecovery::class])
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => view('filament.system-switcher', ['current' => $this->system]))
            ->middleware([
                EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, AuthenticateSession::class,
                ShareErrorsFromSession::class, VerifyCsrfToken::class, SubstituteBindings::class,
                DisableBladeIconComponents::class, DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
