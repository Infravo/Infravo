<?php

namespace App\Api;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Shared code path for REST and MCP: checks token abilities and policies, filters, writes through the models
 * (so their validation and deletion protection apply) and outputs only the released fields.
 */
final class RecordService
{
    public const int DEFAULT_PER_PAGE = 25;

    public const int MAX_PER_PAGE = 100;

    public function __construct(private readonly ResourceRegistry $registry) {}

    public function definition(string $slug): ApiResourceDefinition
    {
        abort_unless($this->registry->has($slug), 404, 'Unknown resource.');

        return $this->registry->get($slug);
    }

    /** @return array<string, array<string, mixed>> Resources the user may read, with the actions available to them. */
    public function describeFor(User $user): array
    {
        $described = [];
        foreach ($this->registry->all() as $slug => $definition) {
            $gate = Gate::forUser($user);
            if (! $gate->allows('viewAny', $definition->authorizeModel())) {
                continue;
            }
            $described[$slug] = [...$definition->describe(),
                'create' => $definition->canCreate() && $user->tokenCan('write'),
                'update' => $definition->canUpdate() && $user->tokenCan('write'),
                'delete' => $definition->canDelete() && $user->tokenCan('delete'),
            ];
        }

        return $described;
    }

    /**
     * @param  array{filter?:array<string,mixed>, q?:?string, sort?:?string, per_page?:int|string|null, page?:int|string|null}  $params
     */
    public function paginate(User $user, string $slug, array $params = []): LengthAwarePaginator
    {
        $definition = $this->authorizeRead($user, $slug);
        Gate::forUser($user)->authorize('viewAny', $definition->authorizeModel());
        $query = $definition->scope($definition->model()::query()->with($definition->with()), $user);
        $this->applyFilters($query, $definition, $params['filter'] ?? []);
        $this->applySearch($query, $definition, $params['q'] ?? null);
        $this->applySort($query, $definition, $params['sort'] ?? null);
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($params['per_page'] ?? self::DEFAULT_PER_PAGE)));

        return $query->paginate($perPage, ['*'], 'page', max(1, (int) ($params['page'] ?? 1)));
    }

    public function find(User $user, string $slug, int|string $id): Model
    {
        $definition = $this->authorizeRead($user, $slug);
        $record = $definition->scope($definition->model()::query()->with($definition->with()), $user)->findOrFail($id);
        Gate::forUser($user)->authorize('view', $definition->authorizeTarget($record));

        return $record;
    }

    /** @param array<string, mixed> $data */
    public function create(User $user, string $slug, array $data): Model
    {
        $definition = $this->definition($slug);
        $this->requireAbility($user, 'write');
        abort_unless($definition->canCreate(), 405, 'This resource cannot be created through the API.');
        Auth::setUser($user);
        $definition->authorizeCreate($user, $data);
        $this->rejectUnknownFields($definition, $data, true);

        return DB::transaction(fn (): Model => $definition->store($user, $data)->refresh()->load($definition->with()));
    }

    /** @param array<string, mixed> $data */
    public function update(User $user, string $slug, int|string $id, array $data): Model
    {
        $definition = $this->definition($slug);
        $this->requireAbility($user, 'write');
        abort_unless($definition->canUpdate(), 405, 'This resource cannot be updated through the API.');
        Auth::setUser($user);
        $record = $this->find($user, $slug, $id);
        Gate::forUser($user)->authorize('update', $definition->authorizeTarget($record));
        $definition->guardChange($record);
        $this->rejectUnknownFields($definition, $data, false);

        return DB::transaction(fn (): Model => $definition->change($record, $user, $data)->refresh()->load($definition->with()));
    }

    public function delete(User $user, string $slug, int|string $id): void
    {
        $definition = $this->definition($slug);
        $this->requireAbility($user, 'delete');
        abort_unless($definition->canDelete(), 405, 'This resource cannot be deleted through the API.');
        Auth::setUser($user);
        $record = $this->find($user, $slug, $id);
        Gate::forUser($user)->authorize('delete', $definition->authorizeTarget($record));
        $definition->guardChange($record);
        DB::transaction(fn () => $record->delete());
    }

    /** @return array<string, mixed> */
    public function present(string $slug, Model $record): array
    {
        return $this->definition($slug)->serialize($record);
    }

    private function authorizeRead(User $user, string $slug): ApiResourceDefinition
    {
        $definition = $this->definition($slug);
        $this->requireAbility($user, 'read');
        Auth::setUser($user);

        return $definition;
    }

    private function requireAbility(User $user, string $ability): void
    {
        abort_unless($user->tokenCan($ability), 403, 'The token lacks the "'.ApiAccess::ABILITIES[$ability].'" ability.');
    }

    /** @param array<string, mixed> $data */
    private function rejectUnknownFields(ApiResourceDefinition $definition, array $data, bool $creating): void
    {
        $unknown = array_diff(array_keys($data), $definition->writableFor($creating), $definition->virtualWritable());
        if ($unknown !== []) {
            throw ValidationException::withMessages(collect($unknown)->mapWithKeys(fn (string $field): array => [$field => 'This field is unknown or not writable.'])->all());
        }
    }

    /** @param array<string, mixed> $filters */
    private function applyFilters(Builder $query, ApiResourceDefinition $definition, array $filters): void
    {
        foreach ($filters as $field => $value) {
            if (! in_array($field, $definition->filters(), true)) {
                throw ValidationException::withMessages(['filter.'.$field => 'This field cannot be used as a filter.']);
            }
            $values = array_values(array_filter(array_map('trim', explode(',', (string) (is_array($value) ? implode(',', $value) : $value))), fn (string $item): bool => $item !== ''));
            $query->whereIn($query->getModel()->qualifyColumn($field), $values);
        }
    }

    private function applySearch(Builder $query, ApiResourceDefinition $definition, mixed $search): void
    {
        $search = is_string($search) ? trim($search) : '';
        if ($search === '' || $definition->searchable() === []) {
            return;
        }
        $like = '%'.addcslashes($search, '%_\\').'%';
        $query->where(function (Builder $query) use ($definition, $like): void {
            foreach ($definition->searchable() as $column) {
                $query->orWhere($query->getModel()->qualifyColumn($column), 'like', $like);
            }
        });
    }

    private function applySort(Builder $query, ApiResourceDefinition $definition, mixed $sort): void
    {
        $sortable = array_keys(Arr::where($definition->fields(), fn (string $type): bool => $type !== 'json'));
        $sorts = is_string($sort) && trim($sort) !== '' ? array_map('trim', explode(',', $sort)) : [$definition->defaultSort()];
        foreach ($sorts as $item) {
            $descending = str_starts_with($item, '-');
            $field = ltrim($item, '-');
            if (! in_array($field, $sortable, true)) {
                throw ValidationException::withMessages(['sort' => 'This field cannot be used for sorting: '.$field]);
            }
            $query->orderBy($query->getModel()->qualifyColumn($definition->sortColumns()[$field] ?? $field), $descending ? 'desc' : 'asc');
        }
        $query->orderBy($query->getModel()->qualifyColumn($query->getModel()->getKeyName()));
    }
}
