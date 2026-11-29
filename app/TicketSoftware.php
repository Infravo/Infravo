<?php

namespace App;

use App\Models\SoftwareProduct;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Affected software of a ticket. The software catalog (name and vendor only) is offered, without ignored entries. */
final class TicketSoftware
{
    private static function query(User $actor, bool $employeeContext): Builder
    {
        abort_unless($employeeContext ? SupportAccess::canCreateOwn($actor) : (SupportAccess::canManage($actor) || SupportAccess::canCreateInfravo($actor)), 403);

        return SoftwareProduct::query()->where('is_ignored', false);
    }

    /** @return array<int, string> */
    public static function options(bool $employeeContext, array $include = []): array
    {
        $actor = auth()->user()?->fresh();
        if ($actor === null) {
            return [];
        }

        return self::query($actor, $employeeContext)->orWhereKey($include)->orderBy('name')->get(['id', 'name', 'vendor'])
            ->mapWithKeys(fn (SoftwareProduct $product): array => [$product->id => $product->vendor ? $product->name.' · '.$product->vendor : $product->name])->all();
    }

    /** @return list<int> */
    public static function validateSelection(User $actor, mixed $ids, bool $employeeContext, array $keep = []): array
    {
        $actor = $actor->fresh();
        abort_unless($actor instanceof User, 403);
        $data = Validator::make(['software_ids' => $ids], ['software_ids' => ['array', 'max:50'], 'software_ids.*' => ['required', 'integer', 'distinct']])->validate();
        $ids = array_map('intval', $data['software_ids']);
        $selectable = array_values(array_diff($ids, $keep));
        $available = self::query($actor, $employeeContext)->whereKey($selectable)->count();
        if ($available !== count($selectable)) {
            throw ValidationException::withMessages(['software_ids' => __('Please choose software from the list.')]);
        }

        return $ids;
    }

    /** @param list<int> $ids */
    public static function sync(SupportTicket $ticket, array $ids, bool $employeeContext, bool $creating = false): void
    {
        Gate::authorize($creating ? 'create' : 'update', $creating ? SupportTicket::class : $ticket);
        abort_if($creating && ! $ticket->wasRecentlyCreated, 403);
        abort_if($employeeContext && $ticket->requester_id !== auth()->id(), 403);
        $before = $ticket->softwareProducts()->pluck('software_products.id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $ids = self::validateSelection(auth()->user(), $ids, $employeeContext, $before);
        $ticket->softwareProducts()->sync($ids);
        $ticket->unsetRelation('softwareProducts');
        $after = collect($ids)->sort()->values()->all();
        if ($before !== $after) {
            activity('support-tickets')->performedOn($ticket)->causedBy(auth()->user())->event('software_updated')
                ->withProperties(['added' => array_values(array_diff($after, $before)), 'removed' => array_values(array_diff($before, $after))])->log('Affected software updated');
            if (! $creating) {
                $ticket->notifyRequester(__('Software assignment updated'), __('The affected software of your ticket was updated.'));
            }
        }
    }
}
