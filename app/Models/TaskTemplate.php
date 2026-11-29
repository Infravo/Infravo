<?php

namespace App\Models;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TaskTemplate extends OperationsRecord
{
    public const array KINDS = ['onboarding' => 'Onboarding', 'offboarding' => 'Offboarding', 'other' => 'Other process'];

    protected $fillable = ['name', 'kind', 'items'];

    protected $attributes = ['kind' => 'other'];

    protected function casts(): array
    {
        return ['items' => 'array'];
    }

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('task_templates')->ignore($this->id)],
            'kind' => ['required', Rule::in(array_keys(self::KINDS))],
        ];
    }

    protected function validateRelationships(): void
    {
        $items = array_values(array_filter(array_map(fn (mixed $item): string => is_string($item) ? trim($item) : '', (array) $this->items), fn (string $item): bool => $item !== ''));
        Validator::make(['items' => $items], ['items' => ['required', 'array', 'min:1', 'max:100'], 'items.*' => ['string', 'max:255']], [
            'required' => __('Please enter at least one step.'), 'min' => __('Please enter at least one step.'), 'max' => __('The value is too large.'),
        ])->validate();
        $this->items = $items;
    }
}
