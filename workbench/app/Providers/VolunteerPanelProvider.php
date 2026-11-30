<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Asignua\FilamentChat\FilamentChatPlugin;
use Asignua\FilamentChat\Support\ChatManager;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * A second chat panel for the multi-panel tests: other people, colour and slug than `admin`, no references.
 */
class VolunteerPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        app(ChatManager::class)->allowMultiplePanels();

        return $panel
            ->id('volunteer')
            ->path('volunteer')
            ->login()
            ->databaseNotifications()
            ->plugin(FilamentChatPlugin::make()
                ->users(fn (Builder $query) => $query->where('name', 'like', 'Vol%'))
                ->color('fuchsia')
                ->slug('talk'))
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                // Laravel 13 renamed VerifyCsrfToken to PreventRequestForgery; the string is the Laravel 12 fallback.
                class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class]);
    }
}
