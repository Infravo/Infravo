<?php

namespace App\Filament\Resources\Tasks\Pages;

use App\Filament\InteractsWithDeadlineTimeline;
use App\Filament\OperationsForms;
use App\Filament\Resources\Tasks\TaskResource;
use App\LocalDate;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\TaskEditor;
use App\TaskProcesses;
use App\TimelineWindow;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Relaticle\Flowforge\Board;
use Relaticle\Flowforge\BoardResourcePage;
use Relaticle\Flowforge\Column;
use Relaticle\Flowforge\Services\DecimalPosition;

class ListTasks extends BoardResourcePage
{
    use InteractsWithDeadlineTimeline;

    protected static string $resource = TaskResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.resources.tasks.pages.board';

    public function getTitle(): string|Htmlable
    {
        return __('Tasks');
    }

    public function getBreadcrumb(): ?string
    {
        return __('Overview');
    }

    public function getPageClasses(): array
    {
        return [...parent::getPageClasses(), 'infravo-task-board'];
    }

    public function board(Board $board): Board
    {
        return $board->query(TaskResource::getEloquentQuery()->with('assignee:id,name')
            ->withCount(['subtasks', 'subtasks as completed_subtasks_count' => fn ($query) => $query->where('is_completed', true)]))
            ->recordTitleAttribute('title')->columnIdentifier('status')->positionIdentifier('position')
            ->cardLabel(__('Task'))->pluralCardLabel(__('Tasks'))->searchable(['title', 'description'])->headerToolbar()
            ->columns([
                Column::make('todo')->label(__('Open'))->color('gray'),
                Column::make('in_progress')->label(__('In progress'))->color('info'),
                Column::make('blocked')->label(__('Blocked'))->color('danger'),
                Column::make('done')->label(__('Done'))->color('success'),
            ])
            ->cardSchema(fn (Schema $schema): Schema => $schema->components([
                View::make('filament.components.task-card-details'),
            ]))
            ->recordActions([
                ViewAction::make()->authorize('view')->url(fn (Task $record): string => TaskResource::getUrl('view', ['record' => $record])),
                EditAction::make()->authorize('update')->recordTitleAttribute('title')
                    ->stickyModalHeader()->stickyModalFooter()
                    ->schema(fn (Schema $schema): Schema => TaskResource::form($schema))
                    ->mutateRecordDataUsing(fn (Task $record, array $data): array => [...$data, ...TaskEditor::details($record)])
                    ->using(fn (Task $record, array $data, ListTasks $livewire): Task => TaskEditor::save(
                        $record, $data, $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath(),
                    )),
            ])->cardAction(fn (): string => Gate::allows('update', new Task) ? 'edit' : 'view');
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Create task'))->model(Task::class)->authorize(fn (): bool => Gate::allows('create', Task::class))->url(TaskResource::getUrl('create')),
            Action::make('startProcess')->label(__('Process from template'))->icon('heroicon-o-user-plus')->color('gray')
                ->authorize(fn (): bool => Gate::allows('create', Task::class) && TaskTemplate::query()->exists())
                ->modalHeading(__('Start process from template'))->modalDescription(__('Creates a task with the template\'s checklist. For offboarding, the person\'s assigned devices and licensed software are added.'))
                ->modalSubmitActionLabel(__('Add task'))
                ->schema([
                    Select::make('template_id')->label(__('Template'))->options(fn (): array => TaskTemplate::query()->orderBy('name')->pluck('name', 'id')->all())->required(),
                    Select::make('user_id')->label(__('Person'))->searchable()->live()
                        ->getSearchResultsUsing(fn (string $search): array => User::query()->people()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                        ->getOptionLabelUsing(fn (mixed $value): ?string => User::find($value)?->name)
                        ->helperText(__('For offboarding with device assignment, select a known person.')),
                    TextInput::make('person_name')->label(__('Or enter a name'))->maxLength(120)->requiredWithout('user_id'),
                    OperationsForms::date('date')->label(__('Effective date'))->required()->default(LocalDate::today()->toDateString()),
                ])
                ->action(function (array $data) {
                    $task = TaskProcesses::start(TaskTemplate::findOrFail($data['template_id']), filled($data['user_id'] ?? null) ? User::findOrFail($data['user_id']) : null, $data['person_name'] ?? null, CarbonImmutable::parse($data['date']));
                    Notification::make()->title(__('Task created'))->success()->send();

                    return redirect(TaskResource::getUrl('view', ['record' => $task]));
                }),
        ];
    }

    protected function timelineConfig(): array
    {
        return ['preference' => 'task_timeline_zoom', 'title' => __('Due dates'), 'singular' => __('task'), 'plural' => __('tasks'), 'legend' => []];
    }

    private function timelineQuery(TimelineWindow $window): Builder
    {
        return (clone $this->getFilteredTableQuery())->setEagerLoads([])
            ->select('tasks.*')->whereBetween('due_on', [$window->start->toDateString(), $window->end->toDateString()])
            ->whereIn('status', array_keys(Task::STATUSES));
    }

    protected function timelineEvents(TimelineWindow $window): array
    {
        return $this->timelineQuery($window)->reorder()->orderBy('due_on')->orderBy('id')->get()
            ->filter(fn (Task $task): bool => Gate::allows('view', $task))
            ->map(fn (Task $task): array => [
                'id' => $task->id, 'key' => $task->id.'-due', 'title' => $task->title,
                'date' => $task->due_on->format('Y-m-d'), 'color' => $task->status, 'detail' => __(Task::STATUSES[$task->status]),
            ])->all();
    }

    public function openTimelineRecord(int $taskId): void
    {
        $this->authorizeTimelineAccess();
        $task = $this->timelineQuery($this->timelineWindow())->findOrFail($taskId);
        Gate::authorize('view', $task);
        if (Gate::allows('update', $task)) {
            $this->mountAction('edit', [], ['recordKey' => (string) $task->id]);

            return;
        }
        $this->redirect(TaskResource::getUrl('view', ['record' => $task]));
    }

    public function moveCard(string $cardId, string $targetColumnId, ?string $afterCardId = null, ?string $beforeCardId = null): void
    {
        Gate::authorize('reorder', Task::class);
        Validator::make([
            'status' => $targetColumnId, 'card_id' => $cardId, 'after_id' => $afterCardId, 'before_id' => $beforeCardId,
        ], [
            'status' => ['required', Rule::in(array_keys(Task::STATUSES))],
            'card_id' => ['required', 'integer', 'min:1'],
            'after_id' => ['nullable', 'integer', 'min:1'],
            'before_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();

        DB::transaction(function () use ($cardId, $targetColumnId, $afterCardId, $beforeCardId): void {
            $card = Task::query()->lockForUpdate()->findOrFail($cardId);
            Gate::authorize('update', $card);

            $references = Task::query()->whereIn('id', array_filter([$afterCardId, $beforeCardId]))->lockForUpdate()->get()->keyBy('id');
            foreach ([$afterCardId, $beforeCardId] as $referenceId) {
                if ($referenceId === null) {
                    continue;
                }
                $reference = $references->get($referenceId);
                if ($reference === null || (string) $reference->id === (string) $card->id || $reference->status !== $targetColumnId) {
                    throw ValidationException::withMessages(['position' => __('The target position is no longer available. Please reload the board.')]);
                }
            }
            if ($afterCardId !== null && $beforeCardId !== null
                && bccomp($references->get($afterCardId)->position, $references->get($beforeCardId)->position, 10) >= 0) {
                throw ValidationException::withMessages(['position' => __('Please choose a valid card order.')]);
            }

            parent::moveCard($cardId, $targetColumnId, $afterCardId, $beforeCardId);
        }, 3);
    }

    protected function rebalanceColumn(string $columnId): void
    {
        $records = Task::query()->where('status', $columnId)->orderBy('position')->orderBy('id')->lockForUpdate()->get();
        $positions = DecimalPosition::generateSequence($records->count());

        // Move right from the end, then left from the start, to keep every position unique.
        foreach ($records->reverse() as $index => $record) {
            if (bccomp($positions[$index], $record->position, 10) > 0) {
                $record->update(['position' => $positions[$index]]);
            }
        }
        foreach ($records as $index => $record) {
            if (bccomp($positions[$index], $record->position, 10) < 0) {
                $record->update(['position' => $positions[$index]]);
            }
        }
    }
}
