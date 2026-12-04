<?php

namespace App\Filament\Pages\Auth;

use App\Auth\ResolveSsoUser;
use Filament\Actions\Action;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\View\PanelsRenderHook;

/** Login page of both panels: with Entra sign-in enabled, the Microsoft button comes first and the password form opens via a link. */
class Login extends BaseLogin
{
    public bool $showPasswordForm = false;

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

    private function hidesPasswordForm(): bool
    {
        return ! $this->showPasswordForm && blank($this->userUndertakingMultiFactorAuthentication) && ResolveSsoUser::isConfigured('microsoft');
    }
}
