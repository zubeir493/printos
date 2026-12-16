<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\PrimaryColorAvatarProvider;
use App\Filament\Finance\Pages\AccountStatementReport;
use App\Filament\Finance\Pages\BalanceSheetReport;
use App\Filament\Finance\Pages\GeneralLedgerReport;
use App\Filament\Finance\Pages\IncomeStatementReport;
use App\Filament\Finance\Pages\PayablesAgingReport;
use App\Filament\Finance\Pages\ProfitLossStatementReport;
use App\Filament\Finance\Pages\ReceivablesAgingReport;
use App\Filament\Finance\Pages\TrialBalanceReport;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\UserRoles\UserRoleResource;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('/')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->font('Plus Jakarta Sans')
            ->darkMode(false)
            ->defaultThemeMode(ThemeMode::Light)
            ->spa(hasPrefetching: true)
            ->login()
            ->profile(EditProfile::class)
            ->databaseNotifications()
            ->databaseNotificationsPolling('120s')
            ->defaultAvatarProvider(PrimaryColorAvatarProvider::class)
            ->brandLogo(asset('images/logo.svg'))
            ->favicon(asset('images/favicon.svg'))
            ->brandLogoHeight('2rem')
            ->colors([
                'primary' => Color::Indigo,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
                AccountStatementReport::class,
                BalanceSheetReport::class,
                GeneralLedgerReport::class,
                IncomeStatementReport::class,
                PayablesAgingReport::class,
                ProfitLossStatementReport::class,
                ReceivablesAgingReport::class,
                TrialBalanceReport::class,
            ])
            ->navigationItems([
                NavigationItem::make('Role Blueprints')
                    ->url(fn (): string => UserRoleResource::settingsUrl())
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->sort(905)
                    ->visible(fn (): bool => Gate::allows('manageUserRoles'))
                    ->isActiveWhen(fn (): bool => (request()->routeIs('filament.admin.pages.settings') && request()->query('section') === 'user-roles')
                        || request()->routeIs('filament.admin.resources.user-roles.*')),
            ])
            ->widgets(collect(config('permissions.dashboard_widgets'))->flatten()->unique()->all())
            ->globalSearch(true)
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
            ])
            ->plugins([
                //
            ]);
    }
}
