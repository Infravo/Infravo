<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Read-only snapshot of a user account from the on-premises Active Directory. */
class DirectoryUser extends Model
{
    use HasFactory;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'account_enabled' => 'boolean', 'is_present' => 'boolean', 'baseline' => 'boolean',
            'account_expires_at' => 'datetime', 'created_in_directory_at' => 'datetime', 'last_logon_at' => 'datetime',
            'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime', 'disabled_at' => 'datetime',
        ];
    }

    /** Active means: present in the directory, not disabled and not expired. */
    public function isActive(): bool
    {
        return $this->is_present && $this->account_enabled && ($this->account_expires_at === null || $this->account_expires_at->isFuture());
    }

    public function statusLabel(): string
    {
        return match (true) {
            ! $this->is_present => __('No longer in the directory'),
            ! $this->account_enabled => __('Disabled'),
            $this->account_expires_at !== null && $this->account_expires_at->isPast() => __('Expired'),
            default => __('Active'),
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function onboardingTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'onboarding_task_id');
    }

    public function offboardingTask(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'offboarding_task_id');
    }

    /** The person's devices: via the linked user account or via the name the Intune sync enters as the owner. */
    public function assignedAssets(): Builder
    {
        $names = array_values(array_unique(array_filter(array_map(fn (?string $value): ?string => filled($value) ? mb_strtolower($value) : null, [$this->display_name, $this->user_principal_name, $this->email]))));

        return Asset::query()->where('status', '!=', 'retired')->where(function (Builder $query) use ($names): void {
            $query->whereRaw('1 = 0');
            if ($this->user_id !== null) {
                $query->orWhere('assigned_user_id', $this->user_id);
            }
            if ($names !== []) {
                $query->orWhereRaw('lower(assigned_to) in ('.implode(',', array_fill(0, count($names), '?')).')', $names);
            }
        });
    }
}
