<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\Asset;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Models\User;
use App\Services\Advisories\AdvisoryMatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Installations: all are readable, only manually recorded ones are writable (Intune entries stay read-only). */
class SoftwareInstallationsDefinition extends ApiResourceDefinition
{
    public function slug(): string
    {
        return 'software-installations';
    }

    public function model(): string
    {
        return SoftwareInstallation::class;
    }

    public function label(): string
    {
        return 'Software installations';
    }

    public function fields(): array
    {
        return [
            'id' => 'integer', 'software_product_id' => 'integer', 'asset_id' => 'integer', 'intune_device_id' => 'integer', 'version' => 'string',
            'source' => 'string', 'last_seen_at' => 'datetime', 'note' => 'string', 'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function writable(): array
    {
        return ['software_product_id', 'asset_id', 'version', 'note'];
    }

    public function writableFor(bool $creating): array
    {
        return $creating ? $this->writable() : ['version', 'note'];
    }

    public function authorizeModel(): string
    {
        return SoftwareInstallation::class;
    }

    public function filters(): array
    {
        return ['software_product_id', 'asset_id', 'source'];
    }

    public function searchable(): array
    {
        return ['version', 'note'];
    }

    public function canDelete(): bool
    {
        return true;
    }

    public function guardChange(Model $record): void
    {
        abort_unless($record->isManual(), 403, 'Installations imported from Intune cannot be changed.');
    }

    public function fill(Model $record, array $data, User $user): void
    {
        $validated = Validator::make($data, [
            'software_product_id' => [$record->exists ? 'sometimes' : 'required', 'integer', 'exists:software_products,id'],
            'asset_id' => ['nullable', 'integer', 'exists:assets,id'],
            'version' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['required' => 'This field is required.', 'exists' => 'Please choose an existing entry.'])->validate();
        if (filled($validated['asset_id'] ?? null)) {
            Gate::forUser($user)->authorize('view', Asset::findOrFail($validated['asset_id']));
        }
        if (isset($validated['software_product_id'])) {
            Gate::forUser($user)->authorize('view', SoftwareProduct::findOrFail($validated['software_product_id']));
        }
        $record->forceFill(Arr::only($validated, ['software_product_id', 'asset_id', 'note']));
        if (array_key_exists('version', $data)) {
            $record->forceFill(['version' => trim((string) ($validated['version'] ?? ''))]);
        }
        if (! $record->exists) {
            $record->forceFill(['source' => 'manual', 'version' => trim((string) ($validated['version'] ?? ''))]);
        }
    }

    public function afterSave(Model $record, array $data, User $user): void
    {
        app(AdvisoryMatcher::class)->run();
    }
}
