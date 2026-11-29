<?php

namespace App\Filament\Resources\DirectoryUsers;

use App\Filament\DetailLayout;
use App\Filament\Resources\DirectoryUsers\Pages\ListDirectoryUsers;
use App\Filament\Resources\DirectoryUsers\Pages\ViewDirectoryUser;
use App\Filament\Resources\Tasks\TaskResource;
use App\LocalDate;
use App\Models\DirectoryUser;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Services\Directory\DirectorySync;
use App\TaskProcesses;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class DirectoryUserResource extends Resource
{
    protected static ?string $model = DirectoryUser::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'display_name';

    public static function getNavigationLabel(): string
    {
        return __('Employees (AD)');
    }

    public static function getModelLabel(): string
    {
        return __('Directory employee');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Employees (AD)');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return DirectorySync::enabled() && static::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Devices'))->icon('heroicon-o-computer-desktop')->schema([
                RepeatableEntry::make('assigned_assets')->hiddenLabel()->state(fn (DirectoryUser $record): array => $record->assignedAssets()->orderBy('asset_tag')->get(['asset_tag', 'name', 'serial_number'])->toArray())
                    ->schema([TextEntry::make('asset_tag')->label(__('Inventory no.')), TextEntry::make('name')->label(__('Device')), TextEntry::make('serial_number')->label(__('Serial number'))->placeholder('—')])->columns(3)->placeholder(__('No devices assigned')),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Account'), 'heroicon-o-user', [
                TextEntry::make('display_name')->label(__('Name')),
                TextEntry::make('statusLabel')->label(__('Status'))->state(fn (DirectoryUser $record): string => $record->statusLabel())->badge()
                    ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
                TextEntry::make('sam_account_name')->label(__('Username'))->placeholder('—'),
                TextEntry::make('user_principal_name')->label(__('UPN'))->placeholder('—'),
                TextEntry::make('email')->label(__('E-mail'))->placeholder('—'),
                TextEntry::make('department')->label(__('Department'))->placeholder('—'),
                TextEntry::make('job_title')->label(__('Position'))->placeholder('—'),
                TextEntry::make('last_logon_at')->label(__('Last sign-in'))->dateTime(timezone: 'Europe/Berlin')->placeholder('—'),
                TextEntry::make('first_seen_at')->label(__('First seen'))->dateTime(timezone: 'Europe/Berlin'),
                TextEntry::make('disabled_at')->label(__('Disabled since'))->dateTime(timezone: 'Europe/Berlin')->placeholder('—'),
                TextEntry::make('user.name')->label(__('User account in Infravo'))->placeholder(__('None assigned')),
                TextEntry::make('onboarding_task_id')->label(__('Onboarding task'))->state(fn (DirectoryUser $record): ?string => $record->onboardingTask?->title)->placeholder('—')
                    ->url(fn (DirectoryUser $record): ?string => $record->onboardingTask !== null && Gate::allows('view', $record->onboardingTask) ? TaskResource::getUrl('view', ['record' => $record->onboardingTask]) : null),
                TextEntry::make('offboarding_task_id')->label(__('Offboarding task'))->state(fn (DirectoryUser $record): ?string => $record->offboardingTask?->title)->placeholder('—')
                    ->url(fn (DirectoryUser $record): ?string => $record->offboardingTask !== null && Gate::allows('view', $record->offboardingTask) ? TaskResource::getUrl('view', ['record' => $record->offboardingTask]) : null),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('display_name')->columns([
            TextColumn::make('display_name')->label(__('Name'))->searchable()->sortable()->description(fn (DirectoryUser $record): ?string => $record->job_title),
            TextColumn::make('sam_account_name')->label(__('Username'))->searchable()->sortable()->toggleable(),
            TextColumn::make('email')->label(__('E-mail'))->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('department')->label(__('Department'))->searchable()->sortable()->placeholder('—'),
            TextColumn::make('status')->label(__('Status'))->badge()->state(fn (DirectoryUser $record): string => $record->statusLabel())
                ->color(fn (string $state): string => $state === __('Active') ? 'success' : 'gray'),
            TextColumn::make('devices')->label(__('Devices'))->state(fn (DirectoryUser $record): int => $record->assignedAssets()->count()),
            TextColumn::make('last_logon_at')->label(__('Last sign-in'))->date()->sortable()->placeholder('—')->toggleable(),
            TextColumn::make('first_seen_at')->label(__('First seen'))->date()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('state')->label(__('Status'))->default('active')->options(['active' => __('Active'), 'inactive' => __('Disabled or removed')])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'active' => $query->where('is_present', true)->where('account_enabled', true)->where(fn (Builder $open) => $open->whereNull('account_expires_at')->orWhere('account_expires_at', '>', now())),
                    'inactive' => $query->where(fn (Builder $closed) => $closed->where('is_present', false)->orWhere('account_enabled', false)->orWhere('account_expires_at', '<=', now())),
                    default => $query,
                }),
            SelectFilter::make('department')->label(__('Department'))->options(fn (): array => DirectoryUser::query()->whereNotNull('department')->distinct()->orderBy('department')->pluck('department', 'department')->all()),
            TernaryFilter::make('linked')->label(__('User account in Infravo'))->queries(true: fn (Builder $query) => $query->whereNotNull('user_id'), false: fn (Builder $query) => $query->whereNull('user_id')),
        ])->recordActions([
            ViewAction::make(),
            static::startAction('startOnboarding', __('Start onboarding'), 'onboarding', 'heroicon-o-user-plus'),
            static::startAction('startOffboarding', __('Start offboarding'), 'offboarding', 'heroicon-o-user-minus'),
        ])->emptyStateHeading(__('No accounts yet'))->emptyStateDescription(__('Employees appear here after the first sync with Active Directory.'));
    }

    private static function startAction(string $name, string $label, string $kind, string $icon): Action
    {
        $column = $kind === 'onboarding' ? 'onboarding_task_id' : 'offboarding_task_id';

        return Action::make($name)->label($label)->icon($icon)->color('gray')->requiresConfirmation()
            ->modalDescription(__('Creates a task with the checklist of the first matching template.'))
            ->visible(fn (DirectoryUser $record): bool => $record->{$column} === null && TaskTemplate::where('kind', $kind)->exists())
            ->authorize(fn (): bool => Gate::allows('create', Task::class))
            ->action(function (DirectoryUser $record) use ($kind, $column) {
                $task = TaskProcesses::startForDirectoryUser(TaskTemplate::where('kind', $kind)->orderBy('id')->firstOrFail(), $record, LocalDate::today());
                $record->forceFill([$column => $task->id])->save();
                Notification::make()->title(__('Task created'))->success()->send();

                return redirect(TaskResource::getUrl('view', ['record' => $task]));
            });
    }

    public static function getPages(): array
    {
        return ['index' => ListDirectoryUsers::route('/'), 'view' => ViewDirectoryUser::route('/{record}')];
    }
}
