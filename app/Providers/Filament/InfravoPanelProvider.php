<?php

namespace App\Providers\Filament;

use App\Api\ApiAccess;
use App\ApplicationSettings;
use App\Auth\ResolveSsoUser;
use App\Filament\InitialsAvatarProvider;
use App\Filament\Pages\ApiTokens;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Plugins\DynamicFieldsPlugin;
use App\Filament\Plugins\LogsExplorerPlugin;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Secrets\SecretResource;
use App\Filament\Resources\Workflows\WorkflowResource;
use App\Filament\Support\SolidColors;
use App\Http\Middleware\EnsureSsoConfigured;
use App\Http\Middleware\ResolveSsoPanel;
use App\Http\Middleware\SetLocale;
use App\Http\Responses\PanelLoginResponse;
use App\Models\SsoIdentity;
use Ardavan\FilamentFileExplorer\FilamentFileExplorerPlugin;
use Asmit\ResizedColumn\ResizedColumnPlugin;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use DutchCodingCompany\FilamentSocialite\FilamentSocialitePlugin;
use DutchCodingCompany\FilamentSocialite\Provider;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Js;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use LaBoiteACode\FilamentActivityTimeline\FilamentActivityTimelinePlugin;
use LaBoiteACode\FilamentDashboardWidgets\FilamentDashboardWidgetsPlugin;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Leek\FilamentRightClick\FilamentRightClickPlugin;
use MortalKiller\FilamentPageHeader\PageHeaderPlugin;
use Packstub\Flow\FlowPlugin;
use Relaticle\Flowforge\FlowforgePlugin;
use Rmsramos\Activitylog\ActivitylogPlugin;
use VitisStudio\FilamentHoverSidebar\HoverSidebarPlugin;

class InfravoPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('infravo')
            ->path('app')
            ->spa(hasPrefetching: true)
            ->brandName(fn (): string => app(ApplicationSettings::class)->name())
            ->brandLogo(fn (): View => view('filament.components.brand-logo', ['dark' => false]))
            ->darkModeBrandLogo(fn (): View => view('filament.components.brand-logo', ['dark' => true]))
            ->brandLogoHeight(fn (): string => app(ApplicationSettings::class)->showsNameBelowLogo() ? '3.125rem' : '2rem')
            ->favicon(fn (): string => app(ApplicationSettings::class)->iconUrl())
            ->font(null, url: fn (): string => asset('fonts/infravo-fonts.css'), provider: LocalFontProvider::class)
            ->monoFont('JetBrains Mono', provider: LocalFontProvider::class)
            ->sidebarWidth('16.5rem')
            ->collapsedSidebarWidth('4.5rem')
            ->topbar(false)
            ->login()
            ->profile(EditProfile::class)
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()])
            ->strictAuthorization()->databaseNotifications()
            ->viteTheme('resources/css/filament/solid/theme.css')
            ->assets([Js::make('infravo-pdf-preview', Vite::asset('resources/js/app.js'))->module()])
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_BEFORE, fn (): View => view('filament.components.infravo-menu-brand'))
            ->renderHook(PanelsRenderHook::LAYOUT_START, fn (): View => view('filament.components.solid-mobile-header'))
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => filament()->auth()->check() && filament()->isGlobalSearchEnabled() ? view('filament.components.command-palette')->render() : '')
            ->navigationGroups(collect(['Management', 'IP Address Management', 'Software', 'Finance', 'Automation', 'Administration'])
                ->mapWithKeys(fn (string $group): array => [$group => NavigationGroup::make()->label(fn (): string => __($group))])->all())
            ->resources([RoleResource::class])
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->plugins([
                ResizedColumnPlugin::make()->preserveOnDB(),
                LogsExplorerPlugin::make()
                    ->registerNavigation(false)
                    ->navigationLabel('Application logs')
                    ->navigationGroup('Administration')
                    ->navigationSort(101)
                    ->slug('application-logs')
                    ->channels(['single', 'daily'])
                    ->expandStacks(false)
                    ->discoverUntrackedFiles(false)
                    ->logDirectory(storage_path('logs'))
                    ->canAccessUsing(fn (): bool => Filament::auth()->user()?->hasRole('super_admin') ?? false)
                    ->deletable(false),
                FilamentDashboardWidgetsPlugin::make(),
                FilamentFileExplorerPlugin::make(),
                DynamicFieldsPlugin::make(),
                FlowforgePlugin::make(),
                //                PageHeaderPlugin::make(),
                FlowPlugin::make()
                    ->resource(WorkflowResource::class)
                    ->secretResource(SecretResource::class)
                    ->withoutRunsPage()
                    ->navigationGroup('Automation')
                    ->authorize(fn (): bool => Filament::auth()->user()?->hasRole('super_admin') ?? false)
                    ->withoutApprovalsPage(),
                HoverSidebarPlugin::make()->openDelay(0)->closeDelay(100)->pinnedByDefault(true),
                FilamentRightClickPlugin::make(),

                FilamentShieldPlugin::make()->navigationGroup('Administration'),
                ActivitylogPlugin::make()
                    ->navigationItem(false)
                    ->label(fn (): string => __('Change log'))
                    ->pluralLabel(fn (): string => __('Change logs'))
                    ->navigationGroup('Administration')
                    ->isRestoreActionHidden(true)
                    ->isRestoreModelActionHidden(true),
                FilamentActivityTimelinePlugin::make(),
                FilamentSocialitePlugin::make()
                    ->providers([
                        Provider::make('microsoft')
                            ->label('Microsoft Entra ID')
                            ->stateless(false)
                            ->scopes(['openid', 'profile', 'email', 'User.Read'])
                            ->visible(fn (): bool => ResolveSsoUser::isConfigured('microsoft')),
                    ])
                    ->socialiteUserModelClass(SsoIdentity::class)
                    ->registration(false)
                    ->showDivider(false)
                    ->resolveUserUsing(fn (): ?Authenticatable => null)
                    ->authorizeUserUsing(fn (SocialiteUser $oauthUser): bool => app(ResolveSsoUser::class)
                        ->resolve((string) request()->route('provider'), $oauthUser)
                        ?->canAccessPanel(Filament::getPanel('infravo')) ?? false)
                    ->redirectAfterLoginUsing(fn () => app(PanelLoginResponse::class)->toResponse(request())),
            ])
            ->userMenuItems([
                MenuItem::make()->label(fn (): string => __('API tokens'))->icon('heroicon-o-key')->url(fn (): string => ApiTokens::getUrl())
                    ->visible(fn (): bool => ApiAccess::enabled() && ApiAccess::userMayUse(Filament::auth()->user())),
            ])
            ->colors(SolidColors::all())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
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
                EnsureSsoConfigured::class,
                ResolveSsoPanel::class,
            ])
            ->middleware([SetLocale::class], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
