<?php

namespace App\Filament\Resources\Tasks;

use App\DomainAccess;
use App\Filament\FormLayout;
use App\Filament\Forms\Components\Checklist;
use App\Filament\OperationsForms;
use App\Filament\Resources\Tasks\Pages\CreateTask;
use App\Filament\Resources\Tasks\Pages\EditTask;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Filament\Resources\Tasks\Pages\ViewTask;
use App\Filament\TaskChecklist;
use App\Filament\TaskComments;
use App\Locales;
use App\Models\Task;
use App\Models\TaskLink;
use App\Models\User;
use App\TaskContexts;
use App\TaskEditor;
use BackedEnum;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class TaskResource extends Resource
{
    protected static ?string $model = Task::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getModelLabel(): string
    {
        return __('Task');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Tasks');
    }

    public static function canViewAny(): bool
    {
        return DomainAccess::canRead(Task::class);
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Task'))->schema([
                TextInput::make('title')->label(__('Title'))->required()->maxLength(255)->columnSpanFull(),
                RichEditor::make('description')->label(__('Description'))->minHeight('6rem')->maxHeight('20rem')->maxLength(10000)->columnSpanFull(),
            ]),
            FormLayout::section(__('Organization'))->schema([
                Select::make('status')->label(__('Status'))->options(Locales::labels(Task::STATUSES))->required()->default('todo'),
                Select::make('priority')->label(__('Priority'))->options(Locales::labels(Task::PRIORITIES))->required()->default('normal'),
                OperationsForms::users('assignee_id', __('Responsible person'))
                    ->options(fn (?Task $record): array => OperationsForms::userOptions(User::query()->orderBy('name')->pluck('name', 'id')->all(), $record?->assignee_id))
                    ->preload(false)
                    ->exists(User::class, 'id')->nullable(),
                OperationsForms::date('due_on')->label(__('Due on')),
                Select::make('recurrence')->label(__('Recurrence'))->options(Locales::labels(Task::RECURRENCES))->placeholder(__('None'))
                    ->helperText(__('When completed, the next task is created automatically.'))->columnSpanFull(),
            ])->columns(['default' => 1, 'sm' => 2, 'xl' => 4]),
            Hidden::make('edit_version')->default(0),
            Checklist::make('subtasks')->label(__('Checklist'))->maxItems(100)
                ->formatStateUsing(fn (?array $state): array => TaskChecklist::hydrate($state))
                ->dehydrateStateUsing(fn (Checklist $component, array $state): array => TaskChecklist::dehydrate($component, $state))
                ->columnSpanFull(),
            FormLayout::section(__('References'))->description(__('Connect the task with devices, tickets, contracts or procurements.'))->collapsed()->schema(array_map(
                fn (string $field, array $type) => Select::make($field)->label(__($type['label']))->multiple()->searchable()->preload()->maxItems(50)
                    ->default(fn (): array => TaskContexts::initial($field))
                    ->visible(fn (): bool => $type['resource']::canViewAny())
                    ->options(fn (): array => TaskContexts::options($field))
                    ->getSearchResultsUsing(fn (string $search): array => TaskContexts::options($field, $search))
                    ->getOptionLabelsUsing(fn (array $values): array => TaskContexts::records($field, $values)->mapWithKeys(fn ($record): array => [$record->id => TaskContexts::label($record)])->all()),
                array_keys(TaskContexts::TYPES), array_values(TaskContexts::TYPES)
            ))->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Linked tasks'))->schema([
                Repeater::make('links')->label(__('Linked tasks'))->hiddenLabel()->defaultItems(0)->maxItems(100)->reorderable(false)
                    ->addActionLabel(__('Link task'))
                    ->schema([
                        Select::make('type')->label(__('Relation'))->options(Locales::labels(TaskLink::TYPES))->default('linked')->required()
                            ->validationMessages(['required' => __('Please select a relation.'), 'in' => __('Please select a valid relation.')]),
                        Select::make('target_id')->label(__('Task'))->required()->searchable()
                            ->validationMessages(['required' => __('Please select a task.'), 'in' => __('Please select another available task.')])
                            ->options(fn (?Task $record): array => TaskEditor::targets($record, ''))
                            ->getSearchResultsUsing(fn (string $search, ?Task $record): array => TaskEditor::targets($record, $search))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => TaskEditor::targetLabel($value)),
                    ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            ])->columns(1)->collapsed(),
            static::commentsComponent('form'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('References'))->schema([View::make('filament.components.task-contexts')])->columnSpanFull(),
            Section::make(__('Task'))->schema([
                TextEntry::make('title')->label(__('Title'))->columnSpanFull(),
                TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn (string $state): string => __(Task::STATUSES[$state]))->badge(),
                TextEntry::make('priority')->label(__('Priority'))->formatStateUsing(fn (string $state): string => __(Task::PRIORITIES[$state]))
                    ->badge()->color(fn (string $state): string => Task::PRIORITY_COLORS[$state]),
                TextEntry::make('assignee.name')->label(__('Responsible person'))->placeholder(__('Unassigned')),
                TextEntry::make('due_on')->label(__('Due on'))->date()->placeholder(__('No due date')),
                TextEntry::make('recurrence')->label(__('Recurrence'))->formatStateUsing(fn (?string $state): string => __(Task::RECURRENCES[$state] ?? 'None'))->placeholder(__('None')),
            ])->columns(['default' => 1, 'sm' => 2])->columnSpanFull(),
            Section::make(__('Description'))->schema([
                TextEntry::make('description')->hiddenLabel()->placeholder('—')->columnSpanFull(),
            ])->columns(1)->columnSpanFull(),
            Section::make()->schema([
                View::make('filament.components.task-related-details')->columnSpanFull(),
            ])->columns(1)->columnSpanFull(),
            Section::make()->schema([
                static::commentsComponent('details'),
            ])->columns(1)->columnSpanFull(),
        ])->columns(['default' => 1, 'xl' => 2]);
    }

    private static function commentsComponent(string $context): Livewire
    {
        return Livewire::make(TaskComments::class, fn (?Task $record): array => ['taskId' => $record?->getKey()])
            ->key(fn (?Task $record): string => 'task-comments-'.$context.'-'.$record?->getKey())
            ->visible(fn (?Task $record): bool => $record?->exists ?? false)
            ->columnSpanFull();
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->label(__('Task'))->searchable()->sortable()->wrap(),
            TextColumn::make('status')->label(__('Status'))->badge()
                ->formatStateUsing(fn (string $state): string => __(Task::STATUSES[$state])),
            TextColumn::make('priority')->label(__('Priority'))->badge()
                ->formatStateUsing(fn (string $state): string => __(Task::PRIORITIES[$state]))
                ->color(fn (string $state): string => Task::PRIORITY_COLORS[$state]),
            TextColumn::make('assignee.name')->label(__('Responsible'))->placeholder(__('Unassigned')),
            TextColumn::make('due_on')->label(__('Due on'))->date()->sortable()->placeholder('—'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTasks::route('/'),
            'create' => CreateTask::route('/create'),
            'view' => ViewTask::route('/{record}'),
            'edit' => EditTask::route('/{record}/edit'),
        ];
    }
}
