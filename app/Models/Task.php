<?php

namespace App\Models;

use App\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Relaticle\Flowforge\Services\DecimalPosition;

class Task extends OperationsRecord
{
    public const array STATUSES = ['todo' => 'Open', 'in_progress' => 'In progress', 'blocked' => 'Blocked', 'done' => 'Done'];

    public const array PRIORITIES = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'];

    public const array PRIORITY_COLORS = ['low' => 'gray', 'normal' => 'info', 'high' => 'warning', 'urgent' => 'danger'];

    public const array RECURRENCES = ['daily' => 'Daily', 'weekly' => 'Weekly', 'biweekly' => 'Every 2 weeks', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly', 'semiannually' => 'Semi-annually', 'yearly' => 'Annually'];

    protected $fillable = ['title', 'description', 'status', 'priority', 'assignee_id', 'due_on', 'position', 'recurrence'];

    protected $attributes = ['status' => 'todo', 'priority' => 'normal'];

    protected function casts(): array
    {
        return ['due_on' => 'date:Y-m-d', 'position' => 'decimal:10', 'details_version' => 'integer'];
    }

    protected function validationRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'priority' => ['required', Rule::in(array_keys(self::PRIORITIES))],
            'assignee_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'recurrence' => ['nullable', Rule::in(array_keys(self::RECURRENCES))],
            'position' => ['required', 'numeric', 'regex:/^-?\d{1,10}(\.\d{1,10})?$/'],
        ];
    }

    public function save(array $options = []): bool
    {
        $appendToColumn = ! $this->exists || ($this->isDirty('status') && ! $this->isDirty('position'));

        return $this->getConnection()->transaction(function () use ($options, $appendToColumn): bool {
            $wasOpen = $this->exists && $this->getOriginal('status') !== 'done';
            if ($this->exists) {
                $current = static::query()->lockForUpdate()->findOrFail($this->getKey());
                $this->details_version = $current->details_version + 1;
            }

            if ($appendToColumn) {
                $last = static::query()->where('status', $this->status)->whereKeyNot($this->getKey() ?? 0)
                    ->orderByDesc('position')->lockForUpdate()->first();
                $this->position = $last ? DecimalPosition::after($last->position) : DecimalPosition::forEmptyColumn();
            }

            $saved = parent::save($options);
            if ($saved && $this->status === 'done' && filled($this->recurrence) && $this->wasChanged('status') && $wasOpen) {
                $this->getConnection()->afterCommit(fn () => $this->spawnNextOccurrence());
            }

            return $saved;
        }, 3);
    }

    /** After a recurring task is completed, creates the next task with a reset checklist. */
    private function spawnNextOccurrence(): void
    {
        $current = static::query()->find($this->getKey());
        if ($current === null || $current->status !== 'done' || blank($current->recurrence) || $current->recurrence_spawned_at !== null) {
            return;
        }
        $today = LocalDate::today();
        $due = $current->due_on === null ? $today : CarbonImmutable::parse($current->due_on);
        do {
            $due = self::advance($due, $current->recurrence);
        } while ($due->lte($today));
        static::query()->whereKey($current->getKey())->update(['recurrence_spawned_at' => now()]);
        $next = new static($current->only(['title', 'description', 'priority', 'assignee_id', 'recurrence']));
        $next->due_on = $due->toDateString();
        $next->save();
        foreach ($current->subtasks as $subtask) {
            $copy = new TaskSubtask(['task_id' => $next->id, 'title' => $subtask->title, 'is_completed' => false, 'position' => $subtask->position]);
            $copy->save();
        }
        $next->assets()->sync($current->assets()->pluck('assets.id')->all());
        $next->contracts()->sync($current->contracts()->pluck('contracts.id')->all());
    }

    private static function advance(CarbonImmutable $date, string $recurrence): CarbonImmutable
    {
        return match ($recurrence) {
            'daily' => $date->addDay(),
            'weekly' => $date->addWeek(),
            'biweekly' => $date->addWeeks(2),
            'monthly' => $date->addMonthsNoOverflow(),
            'quarterly' => $date->addMonthsNoOverflow(3),
            'semiannually' => $date->addMonthsNoOverflow(6),
            default => $date->addYearNoOverflow(),
        };
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'asset_task')->withTimestamps();
    }

    public function tickets(): BelongsToMany
    {
        return $this->belongsToMany(SupportTicket::class, 'support_ticket_task')->withTimestamps();
    }

    public function contracts(): BelongsToMany
    {
        return $this->belongsToMany(Contract::class, 'contract_task')->withTimestamps();
    }

    public function procurementRequests(): BelongsToMany
    {
        return $this->belongsToMany(ProcurementRequest::class, 'procurement_request_task')->withTimestamps();
    }

    public function subtasks(): HasMany
    {
        return $this->hasMany(TaskSubtask::class)->orderBy('position')->orderBy('id');
    }

    public function outgoingLinks(): HasMany
    {
        return $this->hasMany(TaskLink::class, 'source_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function incomingLinks(): HasMany
    {
        return $this->hasMany(TaskLink::class, 'target_id');
    }

    protected function validateDeletion(): void
    {
        $links = TaskLink::query()->where('source_id', $this->id)->orWhere('target_id', $this->id)->get();
        static::query()->whereIn('id', $links->flatMap(fn (TaskLink $link): array => [$link->source_id, $link->target_id]))
            ->whereKeyNot($this->id)->increment('details_version');
    }
}
