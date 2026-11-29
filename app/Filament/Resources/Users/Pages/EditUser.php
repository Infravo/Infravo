<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\UserAdministration;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['password'] = null;
        $data['role_ids'] = $this->getRecord()->roles()->pluck('roles.id')->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return UserAdministration::save(auth()->user(), $record, $data);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn (array $messages, string $field): array => ['data.'.$field => $messages])->all());
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resetMultiFactorAuthentication')->label(__('Reset two-factor'))->icon('heroicon-o-shield-exclamation')->color('danger')
                ->visible(fn (User $record): bool => filled($record->getAppAuthenticationSecret()) && UserAdministration::canManage(auth()->user()) && auth()->user()->isNot($record))
                ->requiresConfirmation()->modalDescription(__('The account then signs in with the password only and can set up the authenticator app again in the profile.'))
                ->action(function (User $record): void {
                    UserAdministration::resetMultiFactorAuthentication(auth()->user(), $record);
                    Notification::make()->title(__('Two-factor sign-in reset'))->success()->send();
                }),
            ViewAction::make(),
        ];
    }
}
