<?php

declare(strict_types=1);

namespace App\Domains\It\Filament;

use App\Domains\It\Filament\Auth\Login;
use App\Domains\It\Filament\Auth\Profile;
use App\Http\Middleware\SecurityHeaders;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * IT portal CMS (Filament) at /{IT_ADMIN_PATH}.
 *
 *  - own session guard `it_admin` over the central auth.users (login field),
 *    access only with an it_* role (ItAdminUser::canAccessPanel);
 *  - TOTP app authentication REQUIRED (set up on first login), recovery codes;
 *  - strict authorization: every resource ability goes through an it policy;
 *  - the platform SecurityHeaders middleware is part of the stack (no CSP is
 *    set there, so Filament's inline Alpine/Livewire scripts are unaffected).
 */
final class ItPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('it')
            ->path(trim((string) config('it.admin_path', 'it-admin'), '/'))
            ->authGuard('it_admin')
            ->login(Login::class)
            ->profile(Profile::class, isSimple: false)
            ->multiFactorAuthentication(
                [AppAuthentication::make()->brandName('IT Khorezm CMS')->recoverable()],
                isRequired: true,
            )
            ->strictAuthorization()
            ->brandName('IT Khorezm CMS')
            ->colors(['primary' => Color::Teal])
            ->sidebarCollapsibleOnDesktop()
            ->unsavedChangesAlerts()
            ->navigationGroups(['Content', 'Catalogue', 'Requests', 'System'])
            ->discoverResources(in: app_path('Domains/It/Filament/Resources'), for: 'App\\Domains\\It\\Filament\\Resources')
            ->discoverPages(in: app_path('Domains/It/Filament/Pages'), for: 'App\\Domains\\It\\Filament\\Pages')
            ->pages([Dashboard::class])
            ->widgets([AccountWidget::class])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SecurityHeaders::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
