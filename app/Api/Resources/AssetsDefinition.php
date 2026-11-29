<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\Asset;

class AssetsDefinition extends ApiResourceDefinition
{
    private const array EDITABLE = [
        'supplier_id' => 'integer', 'asset_tag' => 'string', 'name' => 'string', 'category' => 'string', 'manufacturer' => 'string', 'model' => 'string',
        'serial_number' => 'string', 'status' => 'string', 'location' => 'string', 'assigned_user_id' => 'integer', 'assigned_to' => 'string', 'department' => 'string',
        'mac_address_lan' => 'string', 'mac_address_wlan' => 'string', 'mac_address_dock' => 'string', 'network_name' => 'string', 'included_accessories' => 'string',
        'purchased_on' => 'date', 'purchase_cost_cents' => 'cents', 'warranty_until' => 'date', 'support_until' => 'date', 'ip_address_id' => 'integer', 'note' => 'string',
    ];

    public function slug(): string
    {
        return 'assets';
    }

    public function model(): string
    {
        return Asset::class;
    }

    public function label(): string
    {
        return 'Devices';
    }

    public function fields(): array
    {
        return ['id' => 'integer', ...self::EDITABLE, 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function writable(): array
    {
        return array_keys(self::EDITABLE);
    }

    public function filters(): array
    {
        return ['status', 'category', 'supplier_id', 'assigned_user_id', 'department', 'ip_address_id'];
    }

    public function searchable(): array
    {
        return ['asset_tag', 'name', 'serial_number', 'manufacturer', 'model', 'network_name'];
    }

    public function canDelete(): bool
    {
        return true;
    }
}
