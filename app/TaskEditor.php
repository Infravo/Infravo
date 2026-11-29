<?php

namespace App;

use App\Models\Task;
use App\Models\TaskLink;
use App\Models\TaskSubtask;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TaskEditor
{
    /** @return array<string, mixed> */
    public static function details(Task $task): array
    {
        Gate::authorize('view', $task);
        $task->load(['subtasks', 'outgoingLinks.target', 'incomingLinks.source']);

        return [
            ...TaskContexts::details($task),
            'edit_version' => (int) $task->details_version,
            'subtasks' => $task->subtasks->map(fn (TaskSubtask $subtask): array => [
                'id' => $subtask->id, 'title' => $subtask->title, 'is_completed' => $subtask->is_completed,
            ])->all(),
            'links' => self::visibleLinks($task)
                ->map(fn (TaskLink $link): array => [
                    'target_id' => $link->otherTask($task)->id, 'type' => $link->typeFor($task),
                ])->values()->all(),
        ];
    }

    /** @return Collection<int, TaskLink> */
    public static function visibleLinks(Task $task): Collection
    {
        Gate::authorize('view', $task);
        $task->loadMissing(['outgoingLinks.target', 'incomingLinks.source']);

        return $task->outgoingLinks->concat($task->incomingLinks)->sortBy('id')
            ->filter(fn (TaskLink $link): bool => Gate::allows('view', $link->otherTask($task)))->values();
    }

    /** @return array<int, string> */
    public static function targets(?Task $owner, string $search): array
    {
        if (! Gate::allows('viewAny', Task::class)) {
            return [];
        }

        return Task::query()->when($owner?->exists, fn ($query) => $query->whereKeyNot($owner->id))
            ->where('title', 'like', '%'.$search.'%')->orderBy('title')->limit(50)->get()
            ->filter(fn (Task $task): bool => Gate::allows('view', $task) && Gate::allows('update', $task))
            ->mapWithKeys(fn (Task $task): array => [$task->id => $task->title.' (#'.$task->id.')'])->all();
    }

    public static function targetLabel(mixed $id): ?string
    {
        $task = is_numeric($id) ? Task::query()->find($id) : null;

        return $task !== null && Gate::allows('view', $task) ? $task->title.' (#'.$task->id.')' : null;
    }

    /** @param array<string, mixed> $data */
    public static function save(Task $task, array $data, ?string $statePath = null): Task
    {
        try {
            return $task->getConnection()->transaction(fn (): Task => self::persist($task, $data), 3);
        } catch (ValidationException $exception) {
            if ($statePath === null) {
                throw $exception;
            }

            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $visibleField = $statePath.'.'.(str_starts_with($field, 'subtasks.') ? 'subtasks' : $field);
                $errors[$visibleField] = array_values(array_unique([...($errors[$visibleField] ?? []), ...$messages]));
            }
            throw ValidationException::withMessages($errors);
        }
    }

    /** @param array<string, mixed> $data */
    private static function persist(Task $task, array $data): Task
    {
        Gate::authorize($task->exists ? 'update' : 'create', $task->exists ? $task : Task::class);
        Validator::make($data, [
            'edit_version' => [$task->exists ? 'required' : 'nullable', 'integer', 'min:0'],
            'subtasks' => ['sometimes', 'array', 'max:100'],
            'subtasks.*' => ['array:id,title,is_completed'],
            'subtasks.*.id' => ['nullable', 'integer', 'distinct'],
            'subtasks.*.title' => ['required', 'string', 'max:255'],
            'subtasks.*.is_completed' => ['required', 'boolean'],
            'links' => ['sometimes', 'array', 'max:100'],
            'links.*' => ['array:target_id,type'],
            'links.*.target_id' => ['required', 'integer'],
            'links.*.type' => ['required', Rule::in(array_keys(TaskLink::TYPES))],
        ])->validate();

        $links = $task->exists ? TaskLink::query()->where(fn ($query) => $query->where('source_id', $task->id)->orWhere('target_id', $task->id))->get() : collect();
        $taskIds = $links->flatMap(fn (TaskLink $link): array => [$link->source_id, $link->target_id])
            ->merge(collect($data['links'] ?? [])->pluck('target_id'))->push($task->id)->filter()->unique();
        $lockedTasks = Task::query()->whereIn('id', $taskIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($task->exists) {
            $current = $lockedTasks->get($task->id);
            abort_if($current === null, 404);
            Gate::authorize('update', $current);
            if ($current->details_version !== (int) $data['edit_version']) {
                throw ValidationException::withMessages(['title' => __('The task has been changed in the meantime. Please close and open it again.')]);
            }
        }

        $subtasks = $task->exists ? $task->subtasks()->lockForUpdate()->get()->keyBy('id') : collect();
        foreach ($data['subtasks'] ?? [] as $key => $row) {
            if (filled($row['id'] ?? null) && ! $subtasks->has($row['id'])) {
                throw ValidationException::withMessages(['subtasks.'.$key.'.title' => __('This checklist item does not belong to this task.')]);
            }
        }
        $newLinks = [];
        foreach ($data['links'] ?? [] as $key => $row) {
            $target = $lockedTasks->get($row['target_id']);
            if ($target === null || $target->is($task) || ! Gate::allows('view', $target)) {
                throw ValidationException::withMessages(['links.'.$key.'.target_id' => __('Please choose another available task.')]);
            }
            $canonical = self::canonicalLink($task->id ?? 0, $target->id, $row['type']);
            $linkKey = self::linkKey($canonical);
            if (isset($newLinks[$linkKey])) {
                throw ValidationException::withMessages(['links.'.$key.'.target_id' => __('This link already exists.')]);
            }
            $newLinks[$linkKey] = $canonical;
        }

        TaskContexts::validate($data);
        $creating = ! $task->exists;
        $task->fill(Arr::only($data, ['title', 'description', 'status', 'priority', 'assignee_id', 'due_on', 'recurrence']));
        $task->save();
        $task->refresh();
        TaskContexts::sync($task, $data, $creating);
        if (array_key_exists('subtasks', $data)) {
            self::saveSubtasks($task, $subtasks, array_values($data['subtasks']));
        }
        if (array_key_exists('links', $data)) {
            $canonicalLinks = [];
            foreach ($data['links'] as $row) {
                $canonical = self::canonicalLink($task->id, (int) $row['target_id'], $row['type']);
                $canonicalLinks[self::linkKey($canonical)] = $canonical;
            }
            self::saveLinks($task, $links, $canonicalLinks, $lockedTasks);
        }

        return $task->refresh();
    }

    /** @param Collection<int, TaskSubtask> $existing
     * @param  array<int, array{id?: int|null, title: string, is_completed: bool}>  $rows
     */
    private static function saveSubtasks(Task $task, Collection $existing, array $rows): void
    {
        $before = $existing->map(fn (TaskSubtask $subtask): array => [$subtask->id, $subtask->title, $subtask->is_completed, $subtask->position])->values()->all();
        $keptIds = [];
        foreach ($rows as $position => $row) {
            $subtask = filled($row['id'] ?? null) ? $existing->get($row['id']) : new TaskSubtask;
            $subtask->fill(['task_id' => $task->id, 'title' => $row['title'], 'is_completed' => $row['is_completed'], 'position' => $position])->save();
            $keptIds[] = $subtask->id;
        }
        $task->subtasks()->whereNotIn('id', $keptIds)->delete();
        $after = $task->subtasks()->get();
        if ($before !== $after->map(fn (TaskSubtask $subtask): array => [$subtask->id, $subtask->title, $subtask->is_completed, $subtask->position])->values()->all()) {
            activity('tasks')->performedOn($task)->causedBy(auth()->user())->event('checklist_updated')
                ->withProperties(['completed' => $after->where('is_completed', true)->count(), 'total' => $after->count()])->log('Checklist updated');
        }
    }

    /** @param Collection<int, TaskLink> $existing
     * @param  array<string, array{source_id: int, target_id: int, type: string}>  $desired
     * @param  Collection<int, Task>  $tasks
     */
    private static function saveLinks(Task $task, Collection $existing, array $desired, Collection $tasks): void
    {
        $visible = $existing->filter(function (TaskLink $link) use ($task, $tasks): bool {
            $other = $tasks->get($link->source_id === $task->id ? $link->target_id : $link->source_id);

            return $other !== null && Gate::allows('view', $other);
        })->toBase()->keyBy(fn (TaskLink $link): string => self::linkKey($link->only(['source_id', 'target_id', 'type'])));
        $removed = $visible->except(array_keys($desired));
        $added = array_diff_key($desired, $visible->all());
        $affectedIds = collect($added)->merge($removed->map(fn (TaskLink $link): array => $link->only(['source_id', 'target_id', 'type'])))
            ->flatMap(fn (array $link): array => [$link['source_id'], $link['target_id']])->unique()->reject(fn (int $id): bool => $id === $task->id);
        foreach ($affectedIds as $id) {
            Gate::authorize('update', $tasks->get($id));
        }
        foreach ($removed as $link) {
            $link->delete();
        }
        foreach ($added as $attributes) {
            TaskLink::query()->create($attributes);
        }
        if ($removed->isNotEmpty() || $added !== []) {
            Task::query()->whereIn('id', $affectedIds)->increment('details_version');
            foreach ([$task, ...$tasks->only($affectedIds->all())->all()] as $subject) {
                activity('tasks')->performedOn($subject)->causedBy(auth()->user())->event('links_updated')
                    ->withProperties(['added' => count($added), 'removed' => $removed->count()])->log('Task links updated');
            }
        }
    }

    /** @return array{source_id: int, target_id: int, type: string} */
    private static function canonicalLink(int $ownerId, int $targetId, string $type): array
    {
        return match ($type) {
            'blocks' => ['source_id' => $ownerId, 'target_id' => $targetId, 'type' => 'blocker'],
            'blocked_by' => ['source_id' => $targetId, 'target_id' => $ownerId, 'type' => 'blocker'],
            'linked' => ['source_id' => min($ownerId, $targetId), 'target_id' => max($ownerId, $targetId), 'type' => 'linked'],
        };
    }

    /** @param array{source_id: int, target_id: int, type: string} $link */
    private static function linkKey(array $link): string
    {
        return $link['source_id'].':'.$link['target_id'].':'.$link['type'];
    }
}
