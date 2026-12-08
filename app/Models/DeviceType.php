<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DeviceType extends OperationsRecord
{
    protected $fillable = ['name', 'icon'];

    public const array DEFAULTS = ['client' => 'Client / Notebook', 'server' => 'Server', 'network' => 'Network device', 'phone' => 'Mobile phone', 'peripheral' => 'Peripheral', 'iot' => 'IoT', 'other' => 'Other'];

    /** Icons a device type can show; the labels only help to pick one. */
    public const array ICONS = [
        'heroicon-o-computer-desktop' => 'Computer', 'heroicon-o-server-stack' => 'Server', 'heroicon-o-circle-stack' => 'Storage',
        'heroicon-o-signal' => 'Network', 'heroicon-o-wifi' => 'Wi-Fi', 'heroicon-o-globe-alt' => 'Internet', 'heroicon-o-shield-check' => 'Firewall',
        'heroicon-o-device-phone-mobile' => 'Smartphone', 'heroicon-o-device-tablet' => 'Tablet', 'heroicon-o-phone' => 'Desk phone',
        'heroicon-o-printer' => 'Printer', 'heroicon-o-qr-code' => 'Scanner', 'heroicon-o-tv' => 'Display', 'heroicon-o-video-camera' => 'Camera',
        'heroicon-o-speaker-wave' => 'Audio', 'heroicon-o-battery-100' => 'UPS', 'heroicon-o-key' => 'Security key', 'heroicon-o-cpu-chip' => 'IoT',
        'heroicon-o-cube' => 'Other',
    ];

    /** Icons of the built-in device types until one is chosen. */
    public const array DEFAULT_ICONS = ['client' => 'heroicon-o-computer-desktop', 'server' => 'heroicon-o-server-stack', 'network' => 'heroicon-o-signal',
        'phone' => 'heroicon-o-device-phone-mobile', 'peripheral' => 'heroicon-o-printer', 'iot' => 'heroicon-o-cpu-chip', 'other' => 'heroicon-o-cube'];

    public function iconName(): string
    {
        return $this->icon ?? self::DEFAULT_ICONS[$this->code] ?? 'heroicon-o-cube';
    }

    protected function validationRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('device_types')->ignore($this->id)],
            'icon' => ['nullable', Rule::in(array_keys(self::ICONS))],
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
