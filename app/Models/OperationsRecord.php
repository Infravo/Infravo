<?php

namespace App\Models;

use App\Modules;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Packstub\Flow\Concerns\HasWorkflows;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

abstract class OperationsRecord extends Model
{
    use HasFactory, HasWorkflows, LogsActivity;

    abstract protected function validationRules(): array;

    protected static function booted(): void
    {
        static::saving(function (self $record): void {
            foreach ($record->getAttributes() as $key => $value) {
                if ($record->hasCast($key, ['encrypted'])) {
                    $value = $record->getAttribute($key);
                }
                if (is_string($value)) {
                    $normalized = trim($value) === '' ? null : trim($value);
                    if ($normalized !== $value) {
                        $record->setAttribute($key, $normalized);
                    }
                }
            }
            $validationData = $record->getAttributes();
            foreach (array_keys($validationData) as $key) {
                if ($record->hasCast($key, ['encrypted'])) {
                    $validationData[$key] = $record->getAttribute($key);
                }
            }
            Validator::make($validationData, $record->validationRules(), [
                'required' => __('This field is required.'), 'unique' => __('This entry already exists.'),
                'exists' => __('Please select an existing entry.'), 'in' => __('Please make a valid selection.'),
                'integer' => __('Please enter a whole number.'), 'min' => __('The value is too small.'), 'max' => __('The value is too large.'),
                'date_format' => __('Please enter a valid date.'), 'after_or_equal' => __('The date must not be before the start.'),
                'mac_address' => __('Please enter a valid MAC address (e.g. 02:00:00:00:00:01).'),
            ])->validate();
            $record->validateRelationships();
        });
    }

    protected function validateRelationships(): void {}

    protected function validateDeletion(): void {}

    protected function authorizeReference(?Model $related, string $field): void
    {
        if ($this->isDirty($field) && $this->{$field} !== null && $related === null) {
            throw ValidationException::withMessages([$field => __('Please select an existing entry.')]);
        }
        if ($this->isDirty($field) && $related !== null && auth()->user() !== null) {
            Modules::bypass(fn () => Gate::authorize('view', $related));
        }
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            if ($this->exists) {
                static::query()->lockForUpdate()->findOrFail($this->getKey());
            }

            return parent::save($options);
        }, 3);
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            if ($this->exists) {
                static::query()->lockForUpdate()->findOrFail($this->getKey());
                $this->validateDeletion();
            }

            return parent::delete();
        }, 3);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName($this->getTable())
            ->logOnly(array_values(array_filter($this->getFillable(), fn (string $field): bool => ! str_ends_with($field, '_eur'))))
            ->logOnlyDirty()->dontLogEmptyChanges();
    }
}
