<?php

namespace App\Filament\Resources\IntuneScripts;

use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\IntuneScripts\Pages\ManageIntuneScripts;
use App\Models\IntuneScript;
use App\Services\Intune\ScriptPublisher;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class IntuneScriptResource extends Resource
{
    protected static ?string $model = IntuneScript::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-command-line';

    protected static string|UnitEnum|null $navigationGroup = 'Automation';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('PowerShell scripts');
    }

    public static function getModelLabel(): string
    {
        return __('PowerShell script');
    }

    public static function getPluralModelLabel(): string
    {
        return __('PowerShell scripts');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Script'))->description(__('Scripts maintained here can be selected in the “PowerShell via Intune” workflow action.'))->schema([
                TextInput::make('name')->label(__('Label'))->required()->maxLength(120),
                Toggle::make('enabled')->label(__('Available for workflows'))->default(true),
                Textarea::make('description')->label(__('Description'))->rows(2)->maxLength(2000)->columnSpanFull(),
                CodeEditor::make('script_content')->label(__('PowerShell code (.ps1)'))->required()->columnSpanFull()
                    ->hintAction(OperationsForms::help(__('The code is transferred to Intune unchanged; workflow placeholders are not replaced.')))->helperText(__('UTF-8 without BOM · at most 64 KB.')),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Execution'))->description(__('On the first workflow job, this code version is provided as a separate Intune remediation package. The package receives no automatic group assignment.'))->schema([
                Select::make('run_as_account')->label(__('Run as account'))->options(['system' => __('SYSTEM · device permissions'), 'user' => __('Signed-in user')])->default('system')->required(),
                Toggle::make('run_as_32_bit')->label(__('Use 32-bit PowerShell'))->default(false),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Label'))->searchable()->sortable(),
            TextColumn::make('enabled')->label(__('Available'))->formatStateUsing(fn (bool $state): string => $state ? __('Active') : __('Disabled'))->badge()->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            TextColumn::make('run_as_account')->label(__('Run as account'))->formatStateUsing(fn (string $state): string => $state === 'system' ? 'SYSTEM' : __('User')),
            TextColumn::make('version')->label(__('Code version'))->state(fn (IntuneScript $record): string => substr($record->fingerprint(), 0, 12))->extraAttributes(['class' => 'ifv-mono']),
            TextColumn::make('updated_at')->label(__('Updated'))->dateTime()->sortable(),
        ])->recordActions([ActionGroup::make([
            EditAction::make()->modalWidth('7xl')->mutateRecordDataUsing(fn (array $data, IntuneScript $record): array => [...$data, 'script_content' => $record->script_content]),
            Action::make('publish')->label(__('Publish / check in Intune'))->icon('heroicon-o-cloud-arrow-up')->authorize(fn (IntuneScript $record): bool => auth()->user()?->fresh()?->can('update', $record) ?? false)
                ->requiresConfirmation()->modalDescription(__('The current code version is transferred to the configured Intune tenant. No run on devices is requested.'))
                ->action(function (IntuneScript $record): void {
                    try {
                        app(ScriptPublisher::class)->publish($record, $record->snapshot(), auth()->user());
                        Notification::make()->title(__('Script version ready in Intune'))->success()->send();
                    } catch (ValidationException $exception) {
                        Notification::make()->title(__('Publication not confirmed'))->body(collect($exception->errors())->flatten()->first())->danger()->persistent()->send();
                    }
                }),
            DeleteAction::make(),
        ])->iconButton()->hiddenLabel()->color('gray')])->emptyStateHeading(__('No PowerShell scripts yet'))->emptyStateDescription(__('Create a script and then select it in a workflow.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageIntuneScripts::route('/')];
    }
}
