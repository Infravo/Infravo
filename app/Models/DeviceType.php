<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeviceType extends OperationsRecord
{
    protected $fillable = ['name'];

    public const array DEFAULTS = ['client' => 'Client / Notebook', 'server' => 'Server', 'network' => 'Network device', 'phone' => 'Mobile phone', 'peripheral' => 'Peripheral', 'iot' => 'IoT', 'other' => 'Other'];

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('device_types')->ignore($this->id)],
            'code' => ['required', 'string', 'max:40', Rule::unique('device_types')->ignore($this->id)],
        ];
    }

    public function save(array $options = []): bool
    {
        if (! $this->exists && ! filled($this->code)) {
            $this->code = strtolower((string) Str::ulid());
        }
        if ($this->exists && $this->isDirty('code')) {
            throw ValidationException::withMessages(['name' => __('The internal code of a device type cannot be changed.')]);
        }

        return parent::save($options);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return static::query()->orderBy('name')->pluck('name', 'code')->all();
    }

    public static function defaultCode(string $preferred = 'client'): ?string
    {
        return static::query()->where('code', $preferred)->value('code')
            ?? static::query()->where('code', 'other')->value('code');
    }

    public static function describe(mixed $codes): string
    {
        if (is_string($codes)) {
            $codes = json_decode($codes, true);
        }
        if (empty($codes)) {
            return __('All device types');
        }
        $names = static::query()->whereIn('code', $codes)->pluck('name', 'code')->all();

        return implode(', ', array_map(fn (string $code): string => $names[$code] ?? $code, $codes));
    }

    /** @return HasMany<Asset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'category', 'code');
    }

    public function isInUse(): bool
    {
        return $this->assets()->exists() || Subnet::query()->whereJsonContains('device_type_codes', $this->code)->exists();
    }

    protected function validateDeletion(): void
    {
        if ($this->isInUse()) {
            throw ValidationException::withMessages(['name' => __('This device type is still used by devices or subnets. Change the assignments first.')]);
        }
    }
}
