<?php

namespace App\Providers\Filament;

use App\Filament\Resources\Workspaces\WorkspaceResource;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('Astario')
            ->brandLogo(fn (): HtmlString => new HtmlString(
                '<span style="display:inline-flex;align-items:center;gap:.55rem">'
                .'<img src="'.e(asset('img/logo.svg')).'?v=2" alt="" width="32" height="32" style="border-radius:8px" />'
                .'<span style="font-weight:800;letter-spacing:-0.04em">Astario</span>'
                .'</span>'
            ))
            ->brandLogoHeight('2rem')
            ->favicon(asset('favicon.svg').'?v=2')
            ->colors([
                'primary' => Color::Lime,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->homeUrl(fn (): string => WorkspaceResource::getUrl('index'))
            ->userMenuItems([
                Action::make('sala')
                    ->label('Apri la tua lega')
                    ->icon(Heroicon::OutlinedPlay)
                    ->url('/app'),
            ])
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
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
