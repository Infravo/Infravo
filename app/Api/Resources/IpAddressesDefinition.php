<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\IpAddress;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class IpAddressesDefinition extends ApiResourceDefinition
{
    public function slug(): string
    {
        return 'ip-addresses';
    }

    public function model(): string
    {
        return IpAddress::class;
    }

    public function label(): string
    {
        return 'IP addresses';
    }

    public function fields(): array
    {
        return [
            'id' => 'integer', 'subnet_id' => 'integer', 'address' => 'string', 'allocation_type' => 'string', 'status' => 'string',
            'hostname' => 'string', 'function' => 'string', 'mac_address' => 'string', 'note' => 'string', 'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function writable(): array
    {
        return ['subnet_id', 'address', 'allocation_type', 'status', 'hostname', 'function', 'mac_address', 'note'];
    }

    /** The device is linked through asset_id as in the form (required when creating, unless a hostname is given). */
    public function virtualWritable(): array
    {
        return ['asset_id'];
    }

    public function filters(): array
    {
        return ['subnet_id', 'status', 'allocation_type'];
    }

    public function searchable(): array
    {
        return ['address', 'hostname', 'function', 'mac_address', 'note'];
    }

    public function sortColumns(): array
    {
        return ['address' => 'address_sort'];
    }

    public function canDelete(): bool
    {
        return true;
    }

    public function computed(Model $record): array
    {
        $asset = $record->asset;

        return ['asset' => $asset === null ? null : ['id' => $asset->id, 'name' => $asset->name, 'asset_tag' => $asset->asset_tag]];
    }

    public function fill(Model $record, array $data, User $user): void
    {
        if (! $record->exists && blank($data['asset_id'] ?? null) && blank($data['hostname'] ?? null)) {
            throw ValidationException::withMessages(['asset_id' => 'Please specify a device to assign the IP address to, or a hostname for a host that is not in the inventory.']);
        }
        parent::fill($record, $data, $user);
    }

    public function afterSave(Model $record, array $data, User $user): void
    {
        if (filled($data['asset_id'] ?? null)) {
            $record->linkAsset($data['asset_id']);
        }
    }
}
