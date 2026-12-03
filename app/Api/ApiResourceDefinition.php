<?php

namespace App\Api;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Describes how a model is reachable over REST and MCP. Only the fields listed here are read and written
 * (whitelist), which keeps secrets, encrypted values and approval fields out.
 */
abstract class ApiResourceDefinition
{
    /** @return string Path segment, e.g. "assets" */
    abstract public function slug(): string;

    /** @return class-string<Model> */
    abstract public function model(): string;

    abstract public function label(): string;

    /**
     * Readable attributes with type: string, integer, boolean, date, datetime, json or cents (amount in cents, also as *_eur).
     *
     * @return array<string, string>
     */
    abstract public function fields(): array;

    /** @return list<string> Writable attributes; empty = read only. */
    public function writable(): array
    {
        return [];
    }

    /** @return list<string> Attributes that may be filtered with filter[field]=value. */
    public function filters(): array
    {
        return [];
    }

    /** @return list<string> Attributes for the full-text search (q=). */
    public function searchable(): array
    {
        return [];
    }

    public function defaultSort(): string
    {
        return 'id';
    }

    /** @return array<string, string> Fields that sort by another column, e.g. IP addresses by their numeric sort key. */
    public function sortColumns(): array
    {
        return [];
    }

    /** @return list<string> Writable attributes when creating (true) or updating (false). */
    public function writableFor(bool $creating): array
    {
        return $this->writable();
    }

    /** @return class-string<Model> Model whose policy applies to viewAny/create. */
    public function authorizeModel(): string
    {
        return $this->model();
    }

    /** Record whose policy is checked for view/update/delete (e.g. the ticket of a comment). */
    public function authorizeTarget(Model $record): Model
    {
        return $record;
    }

    /** Checks the right to create; defaults to the model's create policy. */
    public function authorizeCreate(User $user, array $data): void
    {
        Gate::forUser($user)->authorize('create', $this->authorizeModel());
    }

    /** Additional check before updating or deleting (policies do not apply to super admins). */
    public function guardChange(Model $record): void {}

    /** @return list<string> Relations eager-loaded for the output. */
    public function with(): array
    {
        return [];
    }

    /** Creates a record (default: fill the whitelist, save, afterSave). */
    public function store(User $user, array $data): Model
    {
        $record = new ($this->model());
        $this->fill($record, $data, $user);
        $record->save();
        $this->afterSave($record, $data, $user);

        return $record;
    }

    /** Updates a record (default like store). */
    public function change(Model $record, User $user, array $data): Model
    {
        $this->fill($record, $data, $user);
        $record->save();
        $this->afterSave($record, $data, $user);

        return $record;
    }

    public function canCreate(): bool
    {
        return $this->writable() !== [];
    }

    public function canUpdate(): bool
    {
        return $this->writable() !== [];
    }

    public function canDelete(): bool
    {
        return false;
    }

    /** Further restricts the visible records (e.g. own tickets). */
    public function scope(Builder $query, User $user): Builder
    {
        return $query;
    }

    /** Related data as additional output fields (e.g. the device name on an IP address). */
    public function computed(Model $record): array
    {
        return [];
    }

    /** Sets the attributes on the model; defaults to the whitelist from writable(). */
    public function fill(Model $record, array $data, User $user): void
    {
        $record->forceFill(Arr::only($data, $this->writable()));
    }

    /** Runs after saving in the same transaction (e.g. to set relations). */
    public function afterSave(Model $record, array $data, User $user): void {}

    /** @return list<string> Additional input fields not stored on the model (e.g. asset_id). */
    public function virtualWritable(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function serialize(Model $record): array
    {
        $out = [];
        foreach ($this->fields() as $attribute => $type) {
            $value = $record->getAttribute($attribute);
            $out[$attribute] = $this->cast($value, $type);
            if ($type === 'cents') {
                $out[Str::beforeLast($attribute, '_cents').'_eur'] = $value === null ? null : number_format($value / 100, 2, '.', '');
            }
        }

        return [...$out, ...$this->computed($record)];
    }

    private function cast(mixed $value, string $type): mixed
    {
        if ($value instanceof CarbonInterface) {
            return $type === 'date' ? $value->format('Y-m-d') : $value->toIso8601String();
        }

        return match ($type) {
            'integer', 'cents' => $value === null ? null : (int) $value,
            'boolean' => $value === null ? null : (bool) $value,
            'number' => $value === null ? null : (float) $value,
            'json' => is_string($value) ? (json_decode($value, true) ?? $value) : $value,
            default => $value,
        };
    }

    /** @return array<string, mixed> Description for /resources and MCP. */
    public function describe(): array
    {
        return [
            'slug' => $this->slug(), 'label' => $this->label(), 'fields' => $this->fields(),
            'writable_on_create' => [...$this->writableFor(true), ...$this->virtualWritable()],
            'writable_on_update' => [...$this->writableFor(false), ...$this->virtualWritable()], 'filters' => $this->filters(), 'searchable' => $this->searchable(),
            'create' => $this->canCreate(), 'update' => $this->canUpdate(), 'delete' => $this->canDelete(),
        ];
    }
}
