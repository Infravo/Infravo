<?php

namespace App;

use App\Models\ProcurementRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

final class ProcurementAccess
{
    public static function canRequest(User $user): bool
    {
        return self::canRequestInSupport($user) || self::canCreateInfravo($user);
    }

    public static function canRequestInSupport(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('support')) && $user->can('CreateOwn:ProcurementRequest');
    }

    public static function canCreateInfravo(User $user): bool
    {
        return self::canReadAll($user) && $user->can('Create:ProcurementRequest');
    }

    public static function canReview(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo')) && $user->can('Review:ProcurementRequest');
    }

    public static function canApprove(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo')) && $user->can('Approve:ProcurementRequest');
    }

    public static function canReadAll(User $user): bool
    {
        return self::canReview($user) || self::canApprove($user);
    }

    public static function query(Builder $query, User $user): Builder
    {
        if (self::canReadAll($user)) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($user): void {
            $scope->whereRaw('1 = 0');
            if (self::canRequest($user)) {
                $scope->orWhere('requester_id', $user->id);
            }
            if (ProcurementApproval::hasRole($user) && $user->jobTitle?->approval_limit_cents > 0) {
                $scope->orWhere(fn (Builder $assigned): Builder => $assigned->where('approver_id', $user->id)
                    ->where('requester_id', '!=', $user->id)->where('created_by_id', '!=', $user->id)
                    ->where('total_cents', '<=', $user->jobTitle->approval_limit_cents));
            }
        });
    }

    public static function canViewAssigned(User $user, ProcurementRequest $request): bool
    {
        return $request->approver_id === $user->id
            && ProcurementApproval::canCover($user, $request->total_cents, [$request->requester_id, $request->created_by_id]);
    }

    public static function owns(User $user, ProcurementRequest $request): bool
    {
        return $request->requester_id === $user->id && self::canRequest($user);
    }
}
