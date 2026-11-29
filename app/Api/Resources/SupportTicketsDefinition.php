<?php

namespace App\Api\Resources;

use App\Api\ApiResourceDefinition;
use App\Models\SupportTicket;
use App\Models\User;
use App\SupportAccess;
use App\TicketAssets;
use App\TicketSoftware;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/** Tickets: IT creates and edits them as in the Infravo panel; approval fields are read-only. */
class SupportTicketsDefinition extends ApiResourceDefinition
{
    public function slug(): string
    {
        return 'support-tickets';
    }

    public function model(): string
    {
        return SupportTicket::class;
    }

    public function label(): string
    {
        return 'Tickets';
    }

    public function fields(): array
    {
        return [
            'id' => 'integer', 'subject' => 'string', 'description' => 'string', 'status' => 'string', 'priority' => 'string', 'category' => 'string',
            'requester_id' => 'integer', 'assignee_id' => 'integer', 'approval_status' => 'string', 'approver_id' => 'integer',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ];
    }

    public function writable(): array
    {
        return ['subject', 'description', 'category', 'priority', 'status', 'assignee_id'];
    }

    public function writableFor(bool $creating): array
    {
        return $creating ? ['subject', 'description', 'category', 'priority'] : ['category', 'status', 'priority', 'assignee_id'];
    }

    public function virtualWritable(): array
    {
        return ['asset_ids', 'software_ids'];
    }

    public function filters(): array
    {
        return ['status', 'priority', 'category', 'requester_id', 'assignee_id', 'approval_status'];
    }

    public function searchable(): array
    {
        return ['subject', 'description'];
    }

    public function with(): array
    {
        return ['assets', 'softwareProducts'];
    }

    public function scope(Builder $query, User $user): Builder
    {
        if (SupportAccess::canReadAll($user)) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($user): void {
            $scope->where('requester_id', $user->id);
            if (SupportAccess::isApprover($user)) {
                $scope->orWhere(fn (Builder $approvals): Builder => SupportAccess::approvalQuery($approvals, $user));
            }
        });
    }

    public function computed(Model $record): array
    {
        return [
            'number' => $record->number,
            'asset_ids' => $record->assets->pluck('id')->sort()->values()->all(),
            'software_ids' => $record->softwareProducts->pluck('id')->sort()->values()->all(),
        ];
    }

    public function store(User $user, array $data): Model
    {
        $assetIds = Arr::has($data, 'asset_ids') ? TicketAssets::validateSelection($user, $data['asset_ids'] ?? [], false) : null;
        $softwareIds = Arr::has($data, 'software_ids') ? TicketSoftware::validateSelection($user, $data['software_ids'] ?? [], false) : null;
        $ticket = new SupportTicket(Arr::only($data, ['subject', 'description', 'category', 'priority']));
        $ticket->requester()->associate($user);
        $ticket->status = 'new';
        $ticket->assignee_id = null;
        $ticket->save();
        TicketAssets::sync($ticket, $assetIds ?? [], false, true);
        TicketSoftware::sync($ticket, $softwareIds ?? [], false, true);

        return $ticket;
    }

    public function change(Model $record, User $user, array $data): Model
    {
        $assetIds = Arr::has($data, 'asset_ids') ? TicketAssets::validateSelection($user, $data['asset_ids'] ?? [], false) : null;
        $softwareIds = Arr::has($data, 'software_ids') ? TicketSoftware::validateSelection($user, $data['software_ids'] ?? [], false, $record->softwareProducts()->pluck('software_products.id')->map(fn ($id): int => (int) $id)->all()) : null;
        $record->update(Arr::only($data, ['category', 'status', 'priority', 'assignee_id']));
        if ($assetIds !== null) {
            TicketAssets::sync($record, $assetIds, false);
        }
        if ($softwareIds !== null) {
            TicketSoftware::sync($record, $softwareIds, false);
        }

        return $record;
    }
}
