<?php

namespace App;

use App\Models\SupportTicket;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

final class SupportAccess
{
    public static function isEmployee(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('support')) && $user->can('ViewOwn:SupportTicket');
    }

    public static function canCreateOwn(User $user): bool
    {
        return self::isEmployee($user) && $user->can('CreateOwn:SupportTicket');
    }

    public static function canCreateInfravo(User $user): bool
    {
        return self::canReadAll($user) && $user->can('Create:SupportTicket');
    }

    public static function canReadAll(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo'))
            && $user->can('ViewAny:SupportTicket') && $user->can('View:SupportTicket');
    }

    public static function canManage(User $user): bool
    {
        return self::canReadAll($user) && $user->can('Update:SupportTicket');
    }

    public static function isApprover(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('support')) && $user->checkPermissionTo('Approve:SupportTicket', 'web');
    }

    public static function canManageApprovers(User $user): bool
    {
        return $user->hasRole('super_admin') && $user->canAccessPanel(Filament::getPanel('infravo'));
    }

    public static function canReviewApproval(User $user, SupportTicket $ticket): bool
    {
        return self::isApprover($user) && $ticket->category === 'hardware'
            && $ticket->approver_id === $user->id && $ticket->requester_id !== $user->id
            && $ticket->requester()->value('support_approver_id') === $user->id;
    }

    public static function approvalQuery(Builder $query, User $user): Builder
    {
        if (! self::isApprover($user)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('category', 'hardware')->where('approver_id', $user->id)
            ->where('requester_id', '!=', $user->id)
            ->whereHas('requester', fn (Builder $requesters): Builder => $requesters->where('support_approver_id', $user->id));
    }

    /** @return array<int, string> */
    public static function approverOptions(?User $requester = null): array
    {
        return User::whereHas('roles', fn (Builder $roles): Builder => $roles->where('name', 'support_approver')->where('guard_name', 'web'))->with(['roles.permissions', 'permissions'])->orderBy('name')->get()
            ->filter(fn (User $user): bool => $user->id !== $requester?->id && $user->id !== auth()->id() && self::isApprover($user))->pluck('name', 'id')->all();
    }

    /** @return array<int, string> */
    public static function assigneeOptions(): array
    {
        return User::query()->with(['roles.permissions', 'permissions'])->orderBy('name')->get()
            ->filter(fn (User $user): bool => self::canManage($user))->pluck('name', 'id')->all();
    }
}
