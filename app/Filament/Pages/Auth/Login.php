<?php

namespace App\Filament\Pages\Auth;

use App\Auth\ResolveSsoUser;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Login page of both panels: with Entra sign-in enabled, the Microsoft button comes first and the password form opens via a link.
 * A correct password for an account without a role for this panel gets its own message instead of "credentials do not match".
 */
class Login extends BaseLogin
{
    public bool $showPasswordForm = false;

    /** Set when the password was right but the account may not use this panel, so the message can say why instead of "credentials do not match". */
    private ?string $accessDeniedMessage = null;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
                $this->getFormContentComponent(),
                $this->getMultiFactorChallengeFormContentComponent(),
                RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
                Actions::make([
                    Action::make('usePassword')->label(__('Login with Username & Password'))->link()->color('gray')
                        ->action(function (): void {
                            $this->showPasswordForm = true;
                        }),
                ])->alignment(Alignment::Center)->visible(fn (): bool => $this->hidesPasswordForm()),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return parent::getFormContentComponent()
            ->visible(fn (): bool => blank($this->userUndertakingMultiFactorAuthentication) && ! $this->hidesPasswordForm());
    }

    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if (parent::isUserAllowedToAccessPanel($user)) {
            return true;
        }

        $otherPanel = Filament::getPanel(Filament::getCurrentOrDefaultPanel()->getId() === 'support' ? 'infravo' : 'support');
        $this->accessDeniedMessage = $user instanceof User && $user->canAccessPanel($otherPanel)
            ? __('This account cannot use this area. Please sign in at :url instead.', ['url' => $otherPanel->getLoginUrl()])
            : __('This account has no access yet. An administrator has to assign it a role.');

        return false;
    }

    protected function throwFailureValidationException(): never
    {
        if ($this->accessDeniedMessage !== null) {
            throw ValidationException::withMessages(['data.email' => $this->accessDeniedMessage]);
        }

        parent::throwFailureValidationException();
    }

    private function hidesPasswordForm(): bool
    {
        return ! $this->showPasswordForm && blank($this->userUndertakingMultiFactorAuthentication) && ResolveSsoUser::isConfigured('microsoft');
    }
}
