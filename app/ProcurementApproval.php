<?php

namespace App;

use App\Models\JobTitle;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

final class ProcurementApproval
{
    public static function hasRole(User $user): bool
    {
        return SupportAccess::isApprover($user)
            || ($user->hasRole('procurement_management') && $user->hasPermissionTo('Approve:ProcurementRequest', 'web')
                && $user->canAccessPanel(Filament::getPanel('infravo')));
    }

    public static function canCover(User $user, int $totalCents, array $excludedIds = []): bool
    {
        $title = $user->jobTitle;

        return self::hasRole($user) && ! in_array($user->id, $excludedIds, true)
            && $title !== null && $title->approval_limit_cents > 0
            && $totalCents > 0 && $totalCents <= $title->approval_limit_cents;
    }

    /** @return array{approval_job_title_id:int, approval_job_title_name:string, approval_job_title_revision:int, approval_authority_revision:int, approval_limit_cents:int} */
    public static function snapshot(User $user, int $totalCents, array $excludedIds = []): array
    {
        $user = User::lockForUpdate()->findOrFail($user->id);
        $title = JobTitle::whereKey($user->job_title_id)->lockForUpdate()->first();
        $user->setRelation('jobTitle', $title);
        if (! self::canCover($user, $totalCents, $excludedIds)) {
            throw ValidationException::withMessages(['approver_id' => __('Please choose another approver whose job title net limit covers the entire request.')]);
        }

        return ['approval_job_title_id' => $title->id, 'approval_job_title_name' => $title->name, 'approval_job_title_revision' => $title->approval_revision,
            'approval_authority_revision' => $user->approval_authority_revision, 'approval_limit_cents' => $title->approval_limit_cents];
    }

    public static function matches(Model $decision, User $user, int $totalCents, array $excludedIds = []): bool
    {
        $title = $user->jobTitle;

        return self::canCover($user, $totalCents, $excludedIds)
            && $decision->approval_job_title_id === $title->id
            && $decision->approval_job_title_revision === $title->approval_revision
            && $decision->approval_authority_revision === $user->approval_authority_revision
            && $decision->approval_limit_cents === $title->approval_limit_cents;
    }

    /** @return array<int, string> */
    public static function options(int $requesterId, int $totalCents = 1): array
    {
        return User::with(['jobTitle', 'roles.permissions', 'permissions'])->orderBy('name')->get()
            ->filter(fn (User $user): bool => self::canCover($user, max(1, $totalCents), [$requesterId]))
            ->mapWithKeys(fn (User $user): array => [$user->id => $user->name.' · '.$user->jobTitle->name.' · '.__(':amount net', ['amount' => Eur::format($user->jobTitle->approval_limit_cents)])])->all();
    }
}
