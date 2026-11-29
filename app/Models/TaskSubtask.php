<?php

namespace App\Models;

use Database\Factories\TaskSubtaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;

class TaskSubtask extends Model
{
    /** @use HasFactory<TaskSubtaskFactory> */
    use HasFactory;

    protected $fillable = ['task_id', 'title', 'is_completed', 'position'];

    protected function casts(): array
    {
        return ['is_completed' => 'boolean', 'position' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $subtask): void {
            $subtask->title = trim($subtask->title ?? '');
            Validator::make($subtask->getAttributes(), [
                'task_id' => ['required', 'integer', 'exists:tasks,id'],
                'title' => ['required', 'string', 'max:255'],
                'is_completed' => ['required', 'boolean'],
                'position' => ['required', 'integer', 'min:0'],
            ])->validate();
        });
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
