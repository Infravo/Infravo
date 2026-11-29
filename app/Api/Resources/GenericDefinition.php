<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Simple resource without special logic, described only by field lists. */
class GenericDefinition extends ApiResourceDefinition
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, string>  $fields
     * @param  list<string>  $writable
     * @param  list<string>  $filters
     * @param  list<string>  $searchable
     */
    public function __construct(
        private readonly string $slug,
        private readonly string $label,
        private readonly string $model,
        private readonly array $fields,
        private readonly array $writable = [],
        private readonly array $filters = [],
        private readonly array $searchable = [],
        private readonly bool $deletable = false,
        private readonly string $sort = 'id',
        private readonly ?Closure $scope = null,
    ) {}

    public function slug(): string
    {
        return $this->slug;
    }

    public function model(): string
    {
        return $this->model;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function fields(): array
    {
        return $this->fields;
    }

    public function writable(): array
    {
        return $this->writable;
    }

    public function filters(): array
    {
        return $this->filters;
    }

    public function searchable(): array
    {
        return $this->searchable;
    }

    public function scope(Builder $query, User $user): Builder
    {
        return $this->scope === null ? $query : ($this->scope)($query, $user);
    }

    public function canDelete(): bool
    {
        return $this->deletable;
    }

    public function defaultSort(): string
    {
        return $this->sort;
    }
}
