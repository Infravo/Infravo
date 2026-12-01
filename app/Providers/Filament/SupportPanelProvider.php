<?php

namespace App\Providers\Filament;

use App\ApplicationSettings;
use App\Auth\ResolveSsoUser;
use App\Filament\InitialsAvatarProvider;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Support\Resources\SupportApprovals\SupportApprovalResource;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource;
use App\Filament\Support\SolidColors;
use App\Http\Middleware\EnsureSsoConfigured;
use App\Http\Middleware\ResolveSsoPanel;
use App\Http\Middleware\SetLocale;
use App\Http\Responses\PanelLoginResponse;
use App\Models\SsoIdentity;
use App\SupportAccess;
use Asmit\ResizedColumn\ResizedColumnPlugin;
use DutchCodingCompany\FilamentSocialite\FilamentSocialitePlugin;
use DutchCodingCompany\FilamentSocialite\Provider;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Leek\FilamentRightClick\FilamentRightClickPlugin;
use VitisStudio\FilamentHoverSidebar\HoverSidebarPlugin;

class SupportPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('support')->path('support')->brandName(fn (): string => app(ApplicationSettings::class)->name().' Support')
            ->brandLogo(fn (): View => view('filament.components.brand-logo', ['dark' => false]))
            ->darkModeBrandLogo(fn (): View => view('filament.components.brand-logo', ['dark' => true]))
            ->brandLogoHeight(fn (): string => app(ApplicationSettings::class)->showsNameBelowLogo() ? '3.125rem' : '2rem')->favicon(fn (): string => app(ApplicationSettings::class)->iconUrl())
            ->font(null, url: fn (): string => asset('fonts/infravo-fonts.css'), provider: LocalFontProvider::class)
            ->monoFont('JetBrains Mono', provider: LocalFontProvider::class)
            ->sidebarWidth('16.5rem')->collapsedSidebarWidth('4.5rem')->topbar(false)
            ->login()->profile(EditProfile::class)->strictAuthorization()->globalSearch(false)
            ->multiFactorAuthentication([AppAuthentication::make()->recoverable()])
            ->homeUrl(fn (): string => auth()->user() !== null && ! SupportAccess::isEmployee(auth()->user()) && SupportAccess::isApprover(auth()->user())
                ? SupportApprovalResource::getUrl('index', panel: 'support')
                : SupportTicketResource::getUrl('index', panel: 'support'))
            ->viteTheme('resources/css/filament/solid/theme.css')->colors(SolidColors::all())
            ->renderHook(PanelsRenderHook::SIDEBAR_LOGO_BEFORE, fn (): View => view('filament.components.infravo-menu-brand'))
            ->renderHook(PanelsRenderHook::LAYOUT_START, fn (): View => view('filament.components.solid-mobile-header'))
            ->discoverResources(in: app_path('Filament/Support/Resources'), for: 'App\\Filament\\Support\\Resources')
            ->defaultAvatarProvider(InitialsAvatarProvider::class)
            ->plugins([
                ResizedColumnPlugin::make()->preserveOnDB(),
                HoverSidebarPlugin::make()->openDelay(0)->closeDelay(100)->pinnedByDefault(true),
                FilamentRightClickPlugin::make(),
                FilamentSocialitePlugin::make()
                    ->providers([Provider::make('microsoft')->label('Microsoft Entra ID')->stateless(false)
                        ->scopes(['openid', 'profile', 'email', 'User.Read'])
                        ->visible(fn (): bool => ResolveSsoUser::isConfigured('microsoft'))])
                    ->socialiteUserModelClass(SsoIdentity::class)->registration(false)->showDivider(false)
                    ->resolveUserUsing(fn (): ?Authenticatable => null)
                    ->authorizeUserUsing(fn (SocialiteUser $oauthUser): bool => app(ResolveSsoUser::class)
                        ->resolve((string) request()->route('provider'), $oauthUser)
                        ?->canAccessPanel(Filament::getPanel('support')) ?? false)
                    ->redirectAfterLoginUsing(fn () => app(PanelLoginResponse::class)->toResponse(request())),
            ])
            ->middleware([
                EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
                AuthenticateSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class,
                SubstituteBindings::class, DisableBladeIconComponents::class, DispatchServingFilamentEvent::class,
                EnsureSsoConfigured::class, ResolveSsoPanel::class,
            ])
            ->middleware([SetLocale::class], isPersistent: true)
            ->authMiddleware([Authenticate::class]);
    }
}
