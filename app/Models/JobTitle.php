<?php

namespace App\Models;

use App\Eur;
use App\UserAdministration;
use Database\Factories\JobTitleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class JobTitle extends Model
{
    /** @use HasFactory<JobTitleFactory> */
    use HasFactory, LogsActivity;

    private ?int $administrationActorId = null;

    protected $fillable = ['name', 'approval_limit_cents', 'approval_limit_eur'];

    protected $attributes = ['approval_limit_cents' => 0];

    protected $appends = ['approval_limit_eur'];

    protected function casts(): array
    {
        return ['approval_limit_cents' => 'integer', 'approval_revision' => 'integer'];
    }

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('job_titles')->ignore($this->id)],
            'approval_limit_cents' => ['required', 'integer', 'between:0,'.Eur::MAX_CENTS],
        ];
    }

    /** @param array<string, mixed> $data */
    public function saveForAdministration(User $actor, array $data): self
    {
        return $this->getConnection()->transaction(function () use ($actor, $data): self {
            $current = $this->exists ? self::lockForUpdate()->findOrFail($this->id) : $this;
            $current->fill(Arr::only($data, ['name', 'approval_limit_eur', 'approval_limit_cents']));
            $current->administrationActorId = $actor->id;
            try {
                $current->save();
            } finally {
                $current->administrationActorId = null;
            }

            return $current->refresh();
        }, 3);
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            $actor = $this->administrationActorId === null ? null : User::find($this->administrationActorId);
            if ($actor === null || ! UserAdministration::canManage($actor)) {
                throw ValidationException::withMessages(['approval_limit_eur' => __('Job titles can only be changed through the authorised user administration.')]);
            }
            if ($this->exists) {
                self::lockForUpdate()->findOrFail($this->id);
                if ($this->isDirty('approval_limit_cents') && $actor->job_title_id === $this->id) {
                    throw ValidationException::withMessages(['approval_limit_eur' => __('You cannot change your own approval limit. Please ask another administrator.')]);
                }
                if ($this->isDirty('approval_limit_cents')) {
                    $this->approval_revision = (int) self::whereKey($this->id)->value('approval_revision') + 1;
                }
            }
            $this->name = trim((string) $this->name);
            Validator::make($this->getAttributes(), $this->validationRules())->validate();

            return parent::save($options);
        }, 3);
    }

    public function delete(): ?bool
    {
        throw ValidationException::withMessages(['name' => __('Job titles are kept for the approval record.')]);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('job_titles')->logOnly(['name', 'approval_limit_cents', 'approval_revision'])
            ->logOnlyDirty()->dontLogEmptyChanges();
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function getApprovalLimitEurAttribute(): ?string
    {
        return Eur::decimal($this->approval_limit_cents);
    }

    public function setApprovalLimitEurAttribute(mixed $value): void
    {
        $this->approval_limit_cents = Eur::parse($value, 'approval_limit_eur');
    }
}
