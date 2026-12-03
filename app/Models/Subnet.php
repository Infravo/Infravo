<?php

namespace App\Models;

use App\IpAllocation;
use App\IpNetwork;
use Database\Factories\SubnetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packstub\Flow\Concerns\HasWorkflows;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[Fillable(['name', 'cidr', 'location', 'description', 'allocation_ranges', 'device_type_codes', 'assignment', 'port', 'interface', 'vlan_id', 'vlan_name'])]
class Subnet extends Model
{
    /** @use HasFactory<SubnetFactory> */
    use HasFactory, HasWorkflows, LogsActivity;

    /** How addresses in the subnet are handed out; "mixed" is DHCP with additional static addresses. */
    public const array ASSIGNMENTS = ['static' => 'Static', 'dhcp' => 'DHCP', 'mixed' => 'DHCP and static'];

    protected function casts(): array
    {
        return ['family' => 'integer', 'vlan_id' => 'integer', 'allocation_ranges' => 'array', 'device_type_codes' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (Subnet $subnet): void {
            foreach (['location', 'description', 'assignment', 'port', 'interface', 'vlan_id', 'vlan_name'] as $field) {
                if (is_string($subnet->{$field})) {
                    $subnet->{$field} = trim($subnet->{$field}) === '' ? null : trim($subnet->{$field});
                }
            }

            Validator::make($subnet->getAttributes(), [
                'name' => ['required', 'string', 'max:255'],
                'cidr' => ['required', 'string', 'max:64'],
                'location' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:10000'],
                'assignment' => ['nullable', Rule::in(array_keys(self::ASSIGNMENTS))],
                'port' => ['nullable', 'string', 'max:64'],
                'interface' => ['nullable', 'string', 'max:64'],
                'vlan_id' => ['nullable', 'integer', 'between:1,4094'],
                'vlan_name' => ['nullable', 'string', 'max:255'],
            ], [
                'assignment.in' => __('Please select Static, DHCP or DHCP and static as the IP assignment.'),
                'vlan_id.between' => __('The VLAN ID must be between 1 and 4094.'),
            ], [
                'name' => __('Name'), 'cidr' => 'CIDR', 'location' => __('Location'), 'description' => __('Description'), 'assignment' => __('IP assignment'),
                'port' => __('Port'), 'interface' => __('Interface'), 'vlan_id' => __('VLAN ID'), 'vlan_name' => __('VLAN name'),
            ])->validate();
            $codes = $subnet->device_type_codes;
            Validator::make(['device_type_codes' => $codes], [
                'device_type_codes' => ['nullable', 'array', 'list'],
                'device_type_codes.*' => ['required', 'string', 'max:40', 'distinct', 'exists:device_types,code'],
            ], ['device_type_codes.*.exists' => __('Please select an existing device type.')])->validate();
            if (! empty($codes) && DeviceType::query()->whereIn('code', $codes)->lockForUpdate()->get()->count() !== count($codes)) {
                throw ValidationException::withMessages(['device_type_codes' => __('Please select existing device types.')]);
            }
            $subnet->device_type_codes = empty($codes) ? null : array_values($codes);
            try {
                $network = IpNetwork::subnet($subnet->cidr);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['cidr' => $exception->getMessage()]);
            }
            $subnet->cidr = $network['cidr'];
            $subnet->family = $network['family'];
            $subnet->name = trim($subnet->name);
            try {
                $subnet->allocation_ranges = IpAllocation::normalize($subnet->allocation_ranges, $subnet->cidr);
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['allocation_ranges' => $exception->getMessage()]);
            }
            if ($subnet->exists) {
                $stored = static::query()->lockForUpdate()->findOrFail($subnet->getKey());
                if ($stored->cidr !== $subnet->cidr && $subnet->ipAddresses()->exists()) {
                    throw ValidationException::withMessages(['cidr' => __('The CIDR of a subnet in use cannot be changed. Remove or move the assigned IP addresses first.')]);
                }
                if ($subnet->isDirty('device_type_codes') && ! empty($subnet->device_type_codes)
                    && Asset::query()->whereHas('ipAddress', fn (Builder $query): Builder => $query->where('subnet_id', $subnet->getKey()))
                        ->whereNotIn('category', $subnet->device_type_codes)->exists()) {
                    throw ValidationException::withMessages(['device_type_codes' => __('Devices of other types are still assigned in this subnet. Change their IP assignment first or select their device types here as well.')]);
                }
                if ($subnet->isDirty('allocation_ranges') && ! empty($subnet->allocation_ranges)) {
                    foreach ($subnet->ipAddresses()->whereNotNull('allocation_type')->cursor() as $ip) {
                        if (! IpAllocation::contains($subnet->allocation_ranges, $ip->allocation_type, $ip->address)) {
                            throw ValidationException::withMessages(['allocation_ranges' => __('The IP address :address (:type) would be outside its allocation range. Adjust the IP assignment first.', ['address' => $ip->address, 'type' => __(IpAddress::ALLOCATION_TYPES[$ip->allocation_type])])]);
                        }
                    }
                }
            }
            Validator::make(['cidr' => $subnet->cidr], [
                'cidr' => [Rule::unique('subnets', 'cidr')->ignore($subnet->getKey())],
            ], ['cidr.unique' => __('This subnet already exists.')])->validate();
        });
        static::deleting(function (Subnet $subnet): void {
            static::query()->lockForUpdate()->findOrFail($subnet->getKey());
            if ($subnet->ipAddresses()->exists()) {
                throw ValidationException::withMessages(['cidr' => __('A subnet with assigned IP addresses cannot be deleted.')]);
            }
        });
    }

    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options), 3);
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete(), 3);
    }

    /** MySQL changes JSON object key order; only range values and list order are significant. */
    public function originalIsEquivalent(mixed $key): bool
    {
        if ($key === 'allocation_ranges' && array_key_exists($key, $this->original)) {
            return $this->castAttribute($key, $this->attributes[$key] ?? null) == $this->castAttribute($key, $this->original[$key]);
        }

        return parent::originalIsEquivalent($key);
    }

    /** @return HasMany<IpAddress, $this> */
    public function ipAddresses(): HasMany
    {
        return $this->hasMany(IpAddress::class);
    }

    public function allowsDeviceType(string $code): bool
    {
        return empty($this->device_type_codes) || in_array($code, $this->device_type_codes, true);
    }

    public function scopeForDeviceType(Builder $query, string $code): Builder
    {
        return $query->where(fn (Builder $query): Builder => $query->whereNull('device_type_codes')
            ->orWhereJsonLength('device_type_codes', 0)->orWhereJsonContains('device_type_codes', $code));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('subnets')
            ->logOnly(['name', 'cidr', 'location', 'description', 'allocation_ranges', 'device_type_codes', 'assignment', 'port', 'interface', 'vlan_id', 'vlan_name'])->logOnlyDirty()->dontLogEmptyChanges();
    }

    /** @param  list<string>  $alsoTaken  Addresses to skip although they are not recorded yet, e.g. one that is being saved. */
    public function nextAvailableAddress(string $type, array $alsoTaken = []): ?string
    {
        return IpAllocation::nextAvailable($this->allocation_ranges ?? [], $type, $this->ipAddresses()->select('address')->cursor()->map(fn (IpAddress $ip): string => $ip->address)->concat($alsoTaken));
    }
}
