<?php

namespace App;

use App\Models\Asset;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class TicketAssets
{
    private static function query(User $actor, bool $employeeContext): Builder
    {
        if ($employeeContext) {
            abort_unless(SupportAccess::canCreateOwn($actor), 403);

            return Asset::where('assigned_user_id', $actor->id);
        }
        abort_unless(SupportAccess::canManage($actor) || SupportAccess::canCreateInfravo($actor), 403);

        return Asset::query();
    }

    /** @return array<int, string> */
    public static function options(bool $employeeContext): array
    {
        $actor = auth()->user()?->fresh();
        if ($actor === null) {
            return [];
        }

        return self::query($actor, $employeeContext)->orderBy('name')->get(['id', 'asset_tag', 'name'])
            ->mapWithKeys(fn (Asset $asset): array => [$asset->id => $asset->asset_tag.' · '.$asset->name])->all();
    }

    /** @return list<int> */
    public static function validateSelection(User $actor, mixed $ids, bool $employeeContext): array
    {
        $actor = $actor->fresh();
        abort_unless($actor instanceof User, 403);
        $data = Validator::make(['asset_ids' => $ids], ['asset_ids' => ['array', 'max:50'], 'asset_ids.*' => ['required', 'integer', 'distinct']])->validate();
        $ids = array_map('intval', $data['asset_ids']);
        $available = self::query($actor, $employeeContext)->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['assets.id'])->count();
        if ($available !== count($ids)) {
            throw ValidationException::withMessages(['asset_ids' => __('Please select available devices that are released to you.')]);
        }

        return $ids;
    }

    /** @param list<int> $ids */
    public static function sync(SupportTicket $ticket, array $ids, bool $employeeContext, bool $creating = false): void
    {
        Gate::authorize($creating ? 'create' : 'update', $creating ? SupportTicket::class : $ticket);
        abort_if($creating && ! $ticket->wasRecentlyCreated, 403);
        abort_if($employeeContext && $ticket->requester_id !== auth()->id(), 403);
        $ids = self::validateSelection(auth()->user(), $ids, $employeeContext);
        $before = $ticket->assets()->pluck('assets.id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $ticket->assets()->sync($ids);
        $ticket->unsetRelation('assets');
        $after = collect($ids)->sort()->values()->all();
        if ($before !== $after) {
            activity('support-tickets')->performedOn($ticket)->causedBy(auth()->user())->event('assets_updated')
                ->withProperties(['added' => array_values(array_diff($after, $before)), 'removed' => array_values(array_diff($before, $after))])->log('Affected devices updated');
            if (! $creating) {
                $ticket->notifyRequester(__('Device assignment updated'), __('The affected devices of your ticket were updated.'));
            }
        }
    }
}
