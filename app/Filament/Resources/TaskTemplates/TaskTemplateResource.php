<?php

namespace App\Filament\Resources\TaskTemplates;

use App\Filament\FormLayout;
use App\Filament\Resources\TaskTemplates\Pages\ManageTaskTemplates;
use App\Locales;
use App\Models\TaskTemplate;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TaskTemplateResource extends Resource
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $model = TaskTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getModelLabel(): string
    {
        return __('Task template');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Task templates');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Template'))->description(__('When started, a template creates a task with this checklist. For offboarding, the person\'s devices and licensed software are added automatically.'))->schema([
                TextInput::make('name')->label(__('Designation'))->required()->maxLength(255),
                Select::make('kind')->label(__('Type'))->options(Locales::labels(TaskTemplate::KINDS))->required()->default('other'),
                Repeater::make('items')->label(__('Checklist'))->simple(TextInput::make('title')->label(__('Step'))->required()->maxLength(255))
                    ->defaultItems(1)->maxItems(100)->addActionLabel(__('Add step'))->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Designation'))->searchable()->sortable(),
            TextColumn::make('kind')->label(__('Type'))->formatStateUsing(fn (string $state): string => __(TaskTemplate::KINDS[$state] ?? $state))->badge()->color('gray'),
            TextColumn::make('items')->label(__('Steps'))->state(fn (TaskTemplate $record): int => count($record->items)),
        ])->recordActions([ActionGroup::make([EditAction::make(), DeleteAction::make()])->iconButton()->hiddenLabel()->color('gray')])
            ->emptyStateHeading(__('No templates yet'))->emptyStateDescription(__('Create templates for onboarding, offboarding or recurring processes.'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageTaskTemplates::route('/')];
    }
}
