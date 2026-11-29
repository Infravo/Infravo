<?php

namespace App;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

final class DocumentAccess
{
    public static function allowed(User $user, string $ability): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo'))
            && ($user->hasRole('super_admin') || $user->can($ability.':DocumentApproval'));
    }

    public static function canReview(User $user): bool
    {
        return self::allowed($user, 'Review');
    }

    public static function canApprove(User $user): bool
    {
        return self::allowed($user, 'Approve');
    }

    public static function canAccount(User $user): bool
    {
        return self::allowed($user, 'Account');
    }

    public static function canCover(User $user, int $netCents, array $excludedIds = []): bool
    {
        return self::canApprove($user) && ! in_array($user->id, $excludedIds, true)
            && $user->jobTitle !== null && $netCents > 0 && $netCents <= $user->jobTitle->approval_limit_cents;
    }

    public static function query(Builder $query, User $user): Builder
    {
        if (self::canReview($user)) {
            return $query;
        }

        return $query->where(function (Builder $scope) use ($user): void {
            $scope->whereRaw('1 = 0');
            if (self::canApprove($user)) {
                $scope->orWhere('approver_id', $user->id);
            }
            if (self::canAccount($user)) {
                $scope->orWhere(fn (Builder $invoices): Builder => $invoices->whereIn('type', ['invoice', 'credit_note'])->where('accountant_id', $user->id)
                    ->whereIn('status', ['handed_over', 'completed']));
            }
        });
    }

    /** @return array<int,string> */
    public static function approvers(int $netCents, array $excludedIds = []): array
    {
        return User::with(['jobTitle', 'roles.permissions', 'permissions'])->orderBy('name')->get()
            ->filter(fn (User $user): bool => self::canCover($user, max(1, $netCents), $excludedIds))
            ->mapWithKeys(fn (User $user): array => [$user->id => $user->name.' · '.$user->jobTitle->name.' · '.__(':amount net', ['amount' => Eur::format($user->jobTitle->approval_limit_cents)])])->all();
    }
}
