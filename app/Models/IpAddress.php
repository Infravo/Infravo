<?php

namespace App\Models;

use App\IpAllocation;
use App\IpNetwork;
use Database\Factories\IpAddressFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packstub\Flow\Concerns\HasWorkflows;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[Fillable(['subnet_id', 'address', 'allocation_type', 'status', 'hostname', 'function', 'mac_address', 'note'])]
#[Hidden(['address_sort'])]
class IpAddress extends Model
{
    /** @use HasFactory<IpAddressFactory> */
    use HasFactory, HasWorkflows, LogsActivity;

    public const array STATUSES = ['available' => 'Available', 'reserved' => 'Reserved', 'assigned' => 'Assigned'];

    public const array ALLOCATION_TYPES = [...IpAllocation::TYPES, 'dhcp_fixed' => 'DHCP Fixed'];

    protected $attributes = ['status' => 'available'];

    protected static function booted(): void
    {
        static::saving(function (IpAddress $ipAddress): void {
            foreach (['mac_address', 'allocation_type', 'hostname', 'function', 'note'] as $field) {
                if (is_string($ipAddress->{$field}) && trim($ipAddress->{$field}) === '') {
                    $ipAddress->{$field} = null;
                }
            }
            foreach (['hostname', 'function'] as $field) {
                if (is_string($ipAddress->{$field})) {
                    $ipAddress->{$field} = trim($ipAddress->{$field});
                }
            }

            Validator::make($ipAddress->getAttributes(), [
                'subnet_id' => ['required', 'integer'],
                'address' => ['required', 'string', 'max:64'],
                'status' => ['required', Rule::in(array_keys(self::STATUSES))],
                'allocation_type' => ['nullable', Rule::in(array_keys(self::ALLOCATION_TYPES))],
                'hostname' => ['nullable', 'string', 'max:255'],
                'function' => ['nullable', 'string', 'max:500'],
                'mac_address' => ['nullable', 'mac_address'],
                'note' => ['nullable', 'string', 'max:10000'],
            ], [
                'status.in' => __('Please select a valid status.'),
                'allocation_type.in' => __('Please select Static, DHCP or DHCP Fixed as the allocation type.'),
                'mac_address.mac_address' => __('Please enter a valid MAC address (e.g. 02:00:00:00:00:01).'),
            ], [
                'subnet_id' => __('Subnet'), 'address' => __('IP address'), 'allocation_type' => __('Allocation type'), 'status' => __('Status'), 'hostname' => __('Hostname'), 'function' => __('Function'), 'mac_address' => __('MAC address'), 'note' => __('Note'),
            ])->validate();
            $subnet = Subnet::query()->lockForUpdate()->find($ipAddress->subnet_id);
            if ($subnet === null) {
                throw ValidationException::withMessages(['subnet_id' => __('Please select an existing subnet.')]);
            }
            if ($ipAddress->exists && $ipAddress->isDirty('subnet_id')) {
                $asset = Asset::query()->where('ip_address_id', $ipAddress->getKey())->first();
                if ($asset !== null && ! $subnet->allowsDeviceType($asset->category)) {
                    throw ValidationException::withMessages(['subnet_id' => __('The target subnet is not enabled for the device type of the assigned device.')]);
                }
            }
            try {
                $ipAddress->address = IpNetwork::address($ipAddress->address);
                $ipAddress->address_sort = IpNetwork::sortKey($ipAddress->address);
                IpNetwork::validateHost($ipAddress->address, $subnet->cidr);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['address' => $exception->getMessage()]);
            }
            if ($ipAddress->allocation_type !== null && ! empty($subnet->allocation_ranges)
                && ! IpAllocation::contains($subnet->allocation_ranges, $ipAddress->allocation_type, $ipAddress->address)) {
                throw ValidationException::withMessages(['address' => $ipAddress->allocation_type === 'dhcp_fixed'
                    ? __('The IP address is not in any allocation range of the selected subnet.')
                    : __('The IP address is not in any :type allocation range of the selected subnet.', ['type' => __(self::ALLOCATION_TYPES[$ipAddress->allocation_type])])]);
            }
            Validator::make(['address' => $ipAddress->address], [
                'address' => [Rule::unique('ip_addresses', 'address')->where('subnet_id', $subnet->getKey())->ignore($ipAddress->getKey())],
            ], ['address.unique' => __('This IP address already exists in this subnet.')])->validate();
        });
        static::deleting(function (IpAddress $ipAddress): void {
            if (Asset::query()->where('ip_address_id', $ipAddress->getKey())->exists()) {
                throw ValidationException::withMessages(['address' => __('This IP address is still assigned to an inventory device. Remove the assignment first.')]);
            }
        });
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options), 3);
    }

    protected function macAddress(): Attribute
    {
        return Attribute::make(set: function (mixed $value): mixed {
            if (! is_string($value)) {
                return $value;
            }

            $value = strtoupper(str_replace('-', ':', trim($value)));

            return str_contains($value, '.') && filter_var($value, FILTER_VALIDATE_MAC) !== false
                ? implode(':', str_split(str_replace('.', '', $value), 2))
                : $value;
        });
    }

    /** @return BelongsTo<Subnet, $this> */
    public function subnet(): BelongsTo
    {
        return $this->belongsTo(Subnet::class);
    }

    /** @return HasOne<Asset, $this> */
    public function asset(): HasOne
    {
        return $this->hasOne(Asset::class);
    }

    /** Links the address to the device and releases a previous assignment; errors appear on the "Device" field. */
    public function linkAsset(int|string $assetId): void
    {
        $this->getConnection()->transaction(function () use ($assetId): void {
            $asset = Asset::query()->lockForUpdate()->find($assetId);
            if ($asset === null) {
                throw ValidationException::withMessages(['asset_id' => __('Please select an existing device.')]);
            }
            if ((int) $asset->ip_address_id === (int) $this->getKey()) {
                return;
            }
            Gate::authorize('update', $asset);
            foreach (Asset::query()->where('ip_address_id', $this->getKey())->lockForUpdate()->get() as $previous) {
                $previous->ip_address_id = null;
                $previous->save();
            }
            $asset->ip_address_id = $this->getKey();
            try {
                $asset->save();
            } catch (ValidationException $exception) {
                throw ValidationException::withMessages(['asset_id' => $exception->errors()['ip_address_id'] ?? array_merge(...array_values($exception->errors()))]);
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('ip_addresses')
            ->logOnly(['subnet_id', 'address', 'allocation_type', 'status', 'hostname', 'function', 'mac_address', 'note'])->logOnlyDirty()->dontLogEmptyChanges();
    }
}
