<?php

namespace App\Models;

use Database\Factories\TaskLinkFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaskLink extends Model
{
    /** @use HasFactory<TaskLinkFactory> */
    use HasFactory;

    public const array TYPES = ['blocks' => 'blocks', 'blocked_by' => 'is blocked by', 'linked' => 'is linked to'];

    protected $fillable = ['source_id', 'target_id', 'type'];

    protected function casts(): array
    {
        return ['source_id' => 'integer', 'target_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $link): void {
            if ($link->type === 'linked' && $link->source_id > $link->target_id) {
                [$link->source_id, $link->target_id] = [$link->target_id, $link->source_id];
            }
            Validator::make($link->getAttributes(), [
                'source_id' => ['required', 'integer', 'exists:tasks,id'],
                'target_id' => ['required', 'integer', 'exists:tasks,id', 'different:source_id'],
                'type' => ['required', Rule::in(['blocker', 'linked']), Rule::unique('task_links')
                    ->where('source_id', $link->source_id)->where('target_id', $link->target_id)->ignore($link->id)],
            ])->validate();
        });
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'source_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'target_id');
    }

    public function otherTask(Task $task): Task
    {
        return $this->source_id === $task->id ? $this->target : $this->source;
    }

    public function typeFor(Task $task): string
    {
        return $this->type === 'linked' ? 'linked' : ($this->source_id === $task->id ? 'blocks' : 'blocked_by');
    }
}
