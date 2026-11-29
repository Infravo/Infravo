<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\Supplier;

class SuppliersDefinition extends ApiResourceDefinition
{
    private const array EDITABLE = [
        'name' => 'string', 'vat_id' => 'string', 'customer_number' => 'string', 'contact_name' => 'string',
        'email' => 'string', 'phone' => 'string', 'website' => 'string', 'address' => 'string', 'note' => 'string',
    ];

    public function slug(): string
    {
        return 'suppliers';
    }

    public function model(): string
    {
        return Supplier::class;
    }

    public function label(): string
    {
        return 'Suppliers';
    }

    public function fields(): array
    {
        return ['id' => 'integer', ...self::EDITABLE, 'created_at' => 'datetime', 'updated_at' => 'datetime'];
    }

    public function writable(): array
    {
        return array_keys(self::EDITABLE);
    }

    public function searchable(): array
    {
        return ['name', 'customer_number', 'email', 'contact_name'];
    }

    public function defaultSort(): string
    {
        return 'name';
    }

    public function canDelete(): bool
    {
        return true;
    }
}
