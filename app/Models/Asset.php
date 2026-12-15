<?php

namespace App\Models;

use App\Eur;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Packstub\Flow\Engine\Runner;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Asset extends OperationsRecord implements HasMedia
{
    use InteractsWithMedia;

    protected $fillable = ['supplier_id', 'asset_tag', 'name', 'category', 'manufacturer', 'model', 'serial_number', 'status', 'location', 'assigned_user_id', 'assigned_to', 'department', 'mac_address_lan', 'mac_address_wlan', 'mac_address_dock', 'network_name', 'included_accessories', 'windows_product_key', 'purchased_on', 'purchase_cost_cents', 'purchase_cost_eur', 'warranty_until', 'support_until', 'ip_address_id', 'note'];

    protected $hidden = ['windows_product_key'];

    protected $attributes = ['status' => 'in_use', 'creation_source' => 'manual'];

    protected $appends = ['purchase_cost_eur'];

    public const array CATEGORIES = DeviceType::DEFAULTS;

    public const array STATUSES = ['in_stock' => 'In stock', 'in_use' => 'In use', 'out_of_sync' => 'Out of sync', 'repair' => 'In repair', 'retired' => 'Retired'];

    public const array CREATION_SOURCES = ['manual' => 'Manual', 'intune' => 'Intune', 'procurement' => 'Procurement',
        'import' => 'File import', 'workflow' => 'Workflow', 'legacy' => 'Existing stock'];

    public const string PRODUCT_KEY_PATTERN = '/^[A-Z0-9]{5}(?:-[A-Z0-9]{5}){4}$/i';

    protected static function booted(): void
    {
        parent::booted();
        static::deleting(fn (self $asset): int => $asset->softwareInstallations()->where('source', 'manual')->delete());
    }

    public function intuneDevice(): HasOne
    {
        return $this->hasOne(IntuneDevice::class);
    }

    /** Last check-in of the device with Intune; null without Intune or before its first check-in. */
    public function lastSeenAt(): ?Carbon
    {
        $value = $this->intuneDevice?->data['lastSyncDateTime'] ?? null;
        if (! is_string($value) || str_starts_with($value, '0001-')) {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    public function handovers(): BelongsToMany
    {
        return $this->belongsToMany(DeviceHandover::class, 'asset_device_handover')->withTimestamps()->orderByDesc('handed_over_on');
    }

    public function softwareInstallations(): HasMany
    {
        return $this->hasMany(SoftwareInstallation::class);
    }

    public function intuneScriptExecutions(): HasMany
    {
        return $this->hasMany(IntuneScriptExecution::class)->latest()->limit(10);
    }

    protected function casts(): array
    {
        return ['purchase_cost_cents' => 'integer', 'windows_product_key' => 'encrypted', 'assigned_user_id' => 'integer'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function tickets(): BelongsToMany
    {
        return $this->belongsToMany(SupportTicket::class, 'asset_support_ticket')->withTimestamps();
    }

    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class, 'asset_task')->withTimestamps();
    }

    protected function validationRules(): array
    {
        return ['supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'assigned_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'creation_source' => ['required', Rule::in(array_keys(self::CREATION_SOURCES))],
            'asset_tag' => ['required', 'string', 'max:80', Rule::unique('assets')->ignore($this->id)],
            'name' => ['required', 'string', 'max:255'], 'category' => ['required', 'string', 'max:40', 'exists:device_types,code'],
            'status' => ['required', Rule::in(array_keys(self::STATUSES))],
            'manufacturer' => ['nullable', 'string', 'max:255'], 'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'], 'location' => ['nullable', 'string', 'max:255'],
            'assigned_to' => ['nullable', 'string', 'max:255'], 'department' => ['nullable', 'string', 'max:255'],
            'mac_address_lan' => ['nullable', 'mac_address'], 'mac_address_wlan' => ['nullable', 'mac_address'], 'mac_address_dock' => ['nullable', 'mac_address'],
            'network_name' => ['nullable', 'string', 'max:255'], 'included_accessories' => ['nullable', 'string', 'max:10000'],
            'windows_product_key' => ['nullable', 'string', 'regex:'.self::PRODUCT_KEY_PATTERN],
            'purchased_on' => ['nullable', 'date_format:Y-m-d'], 'purchase_cost_cents' => ['nullable', 'integer', 'min:0', 'max:'.Eur::MAX_CENTS],
            'warranty_until' => ['nullable', 'date_format:Y-m-d'], 'support_until' => ['nullable', 'date_format:Y-m-d'],
            'ip_address_id' => ['nullable', 'integer', 'exists:ip_addresses,id', Rule::unique('assets')->ignore($this->id)],
            'note' => ['nullable', 'string', 'max:10000'],
        ];
    }

    protected function macAddressLan(): Attribute
    {
        return self::macAddressAttribute();
    }

    protected function macAddressWlan(): Attribute
    {
        return self::macAddressAttribute();
    }

    protected function macAddressDock(): Attribute
    {
        return self::macAddressAttribute();
    }

    private static function macAddressAttribute(): Attribute
    {
        return Attribute::make(set: fn (mixed $value): mixed => is_string($value) ? strtoupper(str_replace('-', ':', trim($value))) : $value);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return parent::getActivitylogOptions()->logExcept(['windows_product_key']);
    }

    protected function validateRelationships(): void
    {
        $this->authorizeReference($this->supplier()->lockForUpdate()->first(), 'supplier_id');
        if (DeviceType::query()->where('code', $this->category)->lockForUpdate()->first() === null) {
            throw ValidationException::withMessages(['category' => __('Please select an existing device type.')]);
        }
        $ipAddress = $this->ipAddress()->lockForUpdate()->first();
        $this->authorizeReference($ipAddress, 'ip_address_id');
        $subnet = $ipAddress === null ? null : Subnet::query()->lockForUpdate()->findOrFail($ipAddress->subnet_id);
        if ($subnet !== null && ! $subnet->allowsDeviceType($this->category)) {
            throw ValidationException::withMessages(['ip_address_id' => __('This IP address belongs to a subnet that is not enabled for the selected device type.')]);
        }
    }

    public function save(array $options = []): bool
    {
        if ($this->isDirty('assigned_user_id')) {
            if ($this->assigned_user_id !== null) {
                $user = $this->assignedUser()->first();
                if ($user !== null) {
                    $this->assigned_to = $user->name;
                }
            } elseif ($this->getOriginal('assigned_user_id') !== null && ! $this->isDirty('assigned_to')) {
                $this->assigned_to = null;
            }
        }
        if ($this->exists && $this->isDirty('creation_source')) {
            throw ValidationException::withMessages(['creation_source' => __('The original source of a device cannot be changed.')]);
        }
        if (! $this->exists && $this->creation_source === 'manual') {
            if ($this->procurement_request_item_id !== null) {
                $this->creation_source = 'procurement';
            } elseif (Runner::currentRun() !== null) {
                $this->creation_source = 'workflow';
            }
        }
        if (! array_key_exists('category', $this->getAttributes())) {
            $this->category = DeviceType::defaultCode();
        }

        return parent::save($options);
    }

    public function deviceType(): BelongsTo
    {
        return $this->belongsTo(DeviceType::class, 'category', 'code');
    }

    public function procurementItem(): BelongsTo
    {
        return $this->belongsTo(ProcurementRequestItem::class, 'procurement_request_item_id');
    }

    protected function validateDeletion(): void
    {
        if ($this->tickets()->exists()) {
            throw ValidationException::withMessages(['name' => __('This device is linked to tickets. It can be retired instead.')]);
        }
        if ($this->procurement_request_item_id !== null) {
            throw ValidationException::withMessages(['name' => __('This entry is a procurement record and cannot be deleted.')]);
        }
        if ($this->contracts()->exists()) {
            throw ValidationException::withMessages(['name' => __('This device is still assigned to a contract. Remove the assignment first.')]);
        }
        if ($this->handovers()->exists()) {
            throw ValidationException::withMessages(['name' => __('This device is part of a handover protocol. It can be retired instead.')]);
        }
    }

    public function ipAddress(): BelongsTo
    {
        return $this->belongsTo(IpAddress::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function getPurchaseCostEurAttribute(): ?string
    {
        return Eur::decimal($this->purchase_cost_cents);
    }

    public function setPurchaseCostEurAttribute(mixed $value): void
    {
        $this->purchase_cost_cents = Eur::parse($value, 'purchase_cost_eur');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('domain-attachments')
            ->storeConversionsOnDisk('domain-attachments')
            ->acceptsMimeTypes(['application/pdf', 'image/png', 'image/jpeg']);
    }
}
