<?php

namespace App\Filament\Pages;

use App\Services\Audit\AuditTrail;
use App\Services\System\SystemUpdates as UpdaterGateway;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class SystemUpdates extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.system-updates';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static ?string $slug = 'system-updates';

    public function getTitle(): string|Htmlable
    {
        return __('System updates');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('View:SystemUpdates') ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    private function gateway(): UpdaterGateway
    {
        return UpdaterGateway::make();
    }

    private function canUpdate(): bool
    {
        return auth()->user()?->can('Update:SystemUpdates') ?? false;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $gateway = $this->gateway();

        return [
            'installed' => $gateway->installedVersion(), 'phpVersion' => PHP_VERSION, 'updaterAvailable' => $gateway->updaterAvailable(),
            'status' => $gateway->updateStatus(), 'checkIsFresh' => $gateway->checkIsFresh(), 'job' => $gateway->job(), 'log' => $gateway->jobLog(),
            'backup' => $gateway->backupStatus(), 'lastUpdate' => $gateway->lastUpdate(), 'canRollback' => $gateway->canRollback(),
            'statusUrl' => route('infravo.system-updates.status'),
        ];
    }

    protected function getHeaderActions(): array
    {
        $gateway = $this->gateway();
        $available = fn (): bool => $gateway->updaterAvailable() && $this->canUpdate();

        return [
            Action::make('checkNow')->label(__('Check now'))->icon('heroicon-o-arrow-path')->color('gray')
                ->visible($available)->action(fn () => $this->submit('check')),
            Action::make('backupNow')->label(__('Create backup'))->icon('heroicon-o-archive-box-arrow-down')->color('gray')
                ->visible($available)->requiresConfirmation()->modalHeading(__('Create backup'))
                ->modalDescription(__('The database, audit log, files and configuration are backed up. Infravo stays available meanwhile.'))
                ->action(fn () => $this->submit('backup')),
            Action::make('rollback')->label(__('Roll back to previous version'))->icon('heroicon-o-arrow-uturn-left')->color('danger')
                ->visible(fn (): bool => $available() && $gateway->canRollback())
                ->modalHeading(__('Roll back to the version before the update'))
                ->modalDescription(fn (): string => __('Back to :version: all changes since the update (new data, files and audit entries) are lost. Infravo is unavailable for a few minutes meanwhile.', ['version' => $gateway->lastUpdate()['from'] ?? '']))
                ->schema($this->confirmationFields(__('RESET'), __('Type :word to confirm', ['word' => __('RESET')])))
                ->modalSubmitActionLabel(__('Roll back'))
                ->action(fn () => $this->submit('rollback')),
            Action::make('installUpdate')->icon('heroicon-o-arrow-down-circle')->color('primary')
                ->label(fn (): string => __('Update to :version', ['version' => $gateway->updateStatus()['latest'] ?? '']))
                ->visible(fn (): bool => $available() && ($gateway->updateStatus()['available'] ?? false) && ! $gateway->isBusy())
                ->modalHeading(fn (): string => __('Update to :version', ['version' => $gateway->updateStatus()['latest'] ?? '']))
                ->modalDescription(__('Infravo will be unavailable for a few minutes. A backup is created before the update; if the update fails, it is rolled back automatically.'))
                ->requiresConfirmation()->modalIcon('heroicon-o-arrow-down-circle')->modalIconColor('primary')
                ->schema(fn (): array => $this->passwordFields())
                ->modalSubmitActionLabel(__('Update now'))
                ->action(fn () => $this->submit('update', $gateway->updateStatus()['latest'] ?? null)),
        ];
    }

    public function viewChangesAction(): Action
    {
        $gateway = $this->gateway();
        $latest = fn (): string => $gateway->updateStatus()['latest'] ?? '';

        return Action::make('viewChanges')->link()->icon('heroicon-o-document-text')
            ->label(fn (): string => __('View changes in :version', ['version' => $latest()]))
            ->visible(fn (): bool => $gateway->changes() !== [])
            ->modalHeading(fn (): string => __('Changes in :version', ['version' => $latest()]))
            ->modalDescription(fn (): string => __('Installed: :version', ['version' => $gateway->installedVersion()]))
            ->modalIcon('heroicon-o-document-text')->modalWidth(Width::ThreeExtraLarge)
            ->modalContent(fn (): View => view('filament.components.release-changes', ['changes' => $gateway->changes()]))
            ->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
            ->extraModalFooterActions(fn (): array => array_filter([
                ($url = $gateway->updateStatus()['changelog_url'] ?? null) === null ? null
                    : Action::make('openRelease')->label(__('Open on GitHub'))->icon('heroicon-o-arrow-top-right-on-square')->color('gray')->url($url, shouldOpenInNewTab: true),
            ]));
    }

    /** @return list<TextInput> */
    private function confirmationFields(string $expected, string $label): array
    {
        return [
            TextInput::make('confirmation')->label($label)->required()->autocomplete(false)
                ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($expected): void {
                    if (trim((string) $value) !== $expected || $expected === '') {
                        $fail(__('The input does not match.'));
                    }
                }),
            ...$this->passwordFields(),
        ];
    }

    /**
     * Users with a local password confirm with it; users who only sign in via SSO have none to enter.
     *
     * @return list<TextInput>
     */
    private function passwordFields(): array
    {
        if (auth()->user()?->ssoIdentities()->exists()) {
            return [];
        }

        return [
            TextInput::make('password')->label(__('Your password'))->password()->required()->autocomplete('current-password')
                ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! Hash::check((string) $value, (string) auth()->user()?->password)) {
                        $fail(__('The password is incorrect.'));
                    }
                }),
        ];
    }

    private function submit(string $action, ?string $version = null): void
    {
        abort_unless($this->canUpdate(), 403);
        try {
            $this->gateway()->request($action, $version, auth()->user()?->email);
        } catch (ValidationException $exception) {
            Notification::make()->title(__('Job not submitted'))->body(collect($exception->errors())->flatten()->first())->danger()->send();

            return;
        }
        AuditTrail::record('update.requested', 'System job requested: '.UpdaterGateway::ACTIONS[$action], [
            'category' => 'system', 'severity' => in_array($action, ['update', 'rollback'], true) ? 'warning' : 'notice', 'properties' => array_filter(['action' => $action, 'version' => $version]),
        ]);
        $this->dispatch('system-update-requested');
        Notification::make()->title(__('Job submitted'))->body(__('The updater will run it shortly. The progress appears on this page.'))->success()->send();
    }
}
