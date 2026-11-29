<?php

namespace App\Filament\Resources\MailTemplates\Pages;

use App\Filament\Resources\MailTemplates\MailTemplateResource;
use App\Locales;
use App\Mail\MailTemplates;
use App\Models\MailTemplate;
use App\Notifications\MailTemplatePreviewNotification;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class EditMailTemplate extends EditRecord
{
    protected static string $resource = MailTemplateResource::class;

    public function getTitle(): string
    {
        return __(':template (:language)', ['template' => __(MailTemplates::definitions()[$this->getRecord()->key]['label']), 'language' => Locales::SUPPORTED[$this->getRecord()->locale] ?? $this->getRecord()->locale]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sendTest')->label(__('Send test e-mail to me'))->icon('heroicon-o-paper-airplane')->color('gray')
                ->action(function (): void {
                    $email = auth()->user()?->email;
                    abort_if(blank($email), 422);
                    NotificationFacade::route('mail', $email)->notify((new MailTemplatePreviewNotification($this->getRecord()->key, Arr::only($this->form->getState(), MailTemplate::FIELDS)))->locale($this->getRecord()->locale));
                    Notification::make()->title(__('Test e-mail sent'))->body(__('The message with sample data is being sent to :email.', ['email' => $email]))->success()->send();
                }),
            Action::make('resetDefaults')->label(__('Reset to default'))->icon('heroicon-o-arrow-uturn-left')->color('gray')->requiresConfirmation()
                ->action(function (): void {
                    $this->getRecord()->forceFill(array_fill_keys(MailTemplate::FIELDS, null))->save();
                    $this->fillForm();
                    Notification::make()->title(__('Default texts restored'))->success()->send();
                }),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, ...MailTemplates::fields($this->getRecord()->key, $this->getRecord()->locale)];
    }

    /** Unchanged default texts are not saved, so future improvements to the defaults take effect. */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $defaults = MailTemplates::defaults($this->getRecord()->key, $this->getRecord()->locale);
        foreach (MailTemplate::FIELDS as $field) {
            $value = (string) ($data[$field] ?? '');
            $data[$field] = $value === $defaults[$field] ? null : $value;
        }

        return $data;
    }
}
