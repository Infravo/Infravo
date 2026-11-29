<?php

namespace App\Policies;

use App\Models\ProcurementRequest;
use App\Models\User;
use App\ProcurementAccess;
use App\ProcurementApproval;
use App\ProcurementStatus as S;

class ProcurementRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return ProcurementAccess::canReadAll($user) || ProcurementAccess::canRequest($user) || ProcurementApproval::hasRole($user);
    }

    public function view(User $user, ProcurementRequest $request): bool
    {
        return ProcurementAccess::canReadAll($user) || ProcurementAccess::owns($user, $request) || ProcurementAccess::canViewAssigned($user, $request);
    }

    public function create(User $user): bool
    {
        return ProcurementAccess::canRequest($user);
    }

    public function update(User $user, ProcurementRequest $request): bool
    {
        return $request->status->isEditable() && ProcurementAccess::owns($user, $request);
    }

    public function transition(User $user, ProcurementRequest $request, S $to): bool
    {
        if (! $request->status->canTransitionTo($to)) {
            return false;
        }

        return match ($to) {
            S::Submitted => $this->update($user, $request),
            S::Cancelled => ProcurementAccess::owns($user, $request) && in_array($request->status, [S::Draft, S::ChangesRequested, S::Submitted], true),
            S::InReview, S::Completed => ProcurementAccess::canReview($user),
            S::PendingApproval => $request->requiresManagementApproval() && ProcurementAccess::canReview($user),
            S::Approved, S::Rejected, S::ChangesRequested => $request->status === S::InReview
                ? ProcurementAccess::canReview($user)
                : ProcurementAccess::canApprove($user) && ! in_array($user->id, [$request->requester_id, $request->created_by_id, $request->reviewer_id], true),
            default => false,
        };
    }

    public function requestApproval(User $user, ProcurementRequest $request): bool
    {
        return (ProcurementAccess::owns($user, $request) || ProcurementAccess::canReview($user))
            && in_array($request->status, [S::Draft, S::ChangesRequested, S::Submitted, S::InReview, S::PendingApproval, S::Approved, S::SapError], true);
    }

    public function uploadAttachment(User $user, ProcurementRequest $request): bool
    {
        return $this->update($user, $request) || (ProcurementAccess::canReview($user) && in_array($request->status, [S::InReview, S::Ordered, S::PartiallyReceived, S::Received], true));
    }

    public function deleteAttachment(User $user, ProcurementRequest $request): bool
    {
        return $this->update($user, $request);
    }

    public function delete(User $user, ProcurementRequest $request): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
