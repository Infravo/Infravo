<?php

namespace App;

use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\ProcurementRequest;
use App\Models\SupportTicket;
use App\Models\Task;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class TaskContexts
{
    public const array TYPES = [
        'asset_ids' => ['relation' => 'assets', 'label' => 'Devices', 'resource' => AssetResource::class, 'model' => Asset::class],
        'ticket_ids' => ['relation' => 'tickets', 'label' => 'Tickets', 'resource' => SupportTicketResource::class, 'model' => SupportTicket::class],
        'contract_ids' => ['relation' => 'contracts', 'label' => 'Contracts', 'resource' => ContractResource::class, 'model' => Contract::class],
        'procurement_ids' => ['relation' => 'procurementRequests', 'label' => 'Procurement requests', 'resource' => ProcurementRequestResource::class, 'model' => ProcurementRequest::class],
    ];

    public static function label(Model $record): string
    {
        return match (true) {
            $record instanceof Asset => $record->asset_tag.' · '.$record->name,
            $record instanceof SupportTicket => $record->number.' · '.$record->subject,
            $record instanceof Contract => $record->contract_number.' · '.$record->name,
            $record instanceof ProcurementRequest => $record->number.' · '.$record->title,
            default => (string) $record->getKey(),
        };
    }

    /** @return Collection<int, Model> */
    public static function records(string $field, array $ids, bool $lock = false): Collection
    {
        $type = self::TYPES[$field];
        if (! $type['resource']::canViewAny()) {
            return collect();
        }
        $query = $type['resource']::getEloquentQuery()->whereKey($ids)->orderBy($type['model']::make()->qualifyColumn('id'));
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->filter(fn (Model $record): bool => Gate::allows('view', $record));
    }

    /** @return array<int, string> */
    public static function options(string $field, string $search = ''): array
    {
        $type = self::TYPES[$field];
        if (! $type['resource']::canViewAny()) {
            return [];
        }
        $query = $type['resource']::getEloquentQuery();
        if ($search !== '') {
            $query->where($type['model'] === SupportTicket::class ? 'subject' : ($type['model'] === ProcurementRequest::class ? 'title' : 'name'), 'like', '%'.addcslashes($search, '%_\\').'%');
        }

        return $query->limit(100)->get()->filter(fn (Model $record): bool => Gate::allows('view', $record))
            ->mapWithKeys(fn (Model $record): array => [$record->id => self::label($record)])->all();
    }

    /** @return array<string, list<int>> */
    public static function details(Task $task): array
    {
        $data = [];
        foreach (self::TYPES as $field => $type) {
            $ids = $task->{$type['relation']}()->pluck($type['model']::make()->qualifyColumn('id'))->all();
            $data[$field] = self::records($field, $ids)->pluck('id')->all();
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function validate(array $data): void
    {
        foreach (self::TYPES as $field => $type) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            Validator::make($data, [$field => ['array', 'max:50'], $field.'.*' => ['required', 'integer', 'distinct']])->validate();
            if (self::records($field, $data[$field], true)->count() !== count($data[$field])) {
                throw ValidationException::withMessages([$field => __('Please select existing entries that are available to you.')]);
            }
        }
    }

    /** @param array<string, mixed> $data */
    public static function sync(Task $task, array $data, bool $creating): void
    {
        Gate::authorize($creating ? 'create' : 'update', $creating ? Task::class : $task);
        abort_if($creating && ! $task->wasRecentlyCreated, 403);
        self::validate($data);
        foreach (self::TYPES as $field => $type) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $relation = $task->{$type['relation']}();
            $before = $relation->pluck($type['model']::make()->qualifyColumn('id'))->all();
            $visible = self::records($field, $before)->pluck('id')->all();
            $hidden = array_diff($before, $visible);
            $changes = $relation->sync(array_values(array_unique([...$hidden, ...$data[$field]])));
            if ($changes['attached'] !== [] || $changes['detached'] !== []) {
                activity('tasks')->performedOn($task)->causedBy(auth()->user())->event('context_updated')
                    ->withProperties(['type' => $field, 'added' => $changes['attached'], 'removed' => $changes['detached']])->log('Task references updated');
            }
        }
    }

    /** @return list<int> */
    public static function initial(string $field): array
    {
        $id = request()->query('context_id');
        if (request()->query('context') !== $field || ! is_scalar($id) || ! ctype_digit((string) $id)) {
            return [];
        }

        return self::records($field, [(int) $id])->pluck('id')->all();
    }

    /** @return list<array{type:string,label:string,url:string}> */
    public static function entries(Task $task): array
    {
        $entries = [];
        foreach (self::details($task) as $field => $ids) {
            $type = self::TYPES[$field];
            foreach (self::records($field, $ids) as $record) {
                $entries[] = ['type' => __($type['label']), 'label' => self::label($record), 'url' => $type['resource']::getUrl('view', ['record' => $record])];
            }
        }

        return $entries;
    }
}
