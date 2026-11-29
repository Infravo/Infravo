<?php

namespace App\Policies;

use App\DocumentAccess;
use App\Models\DocumentApproval;
use App\Models\User;

class DocumentApprovalPolicy
{
    public function viewAny(User $user): bool
    {
        return DocumentAccess::canReview($user) || DocumentAccess::canApprove($user) || DocumentAccess::canAccount($user);
    }

    public function view(User $user, DocumentApproval $record): bool
    {
        return $this->viewAny($user) && DocumentAccess::query(DocumentApproval::query(), $user)->whereKey($record->id)->exists();
    }

    public function create(User $user): bool
    {
        return DocumentAccess::canReview($user);
    }

    public function update(User $user, DocumentApproval $record): bool
    {
        return DocumentAccess::canReview($user) && $record->isEditable();
    }

    public function delete(User $user, DocumentApproval $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    public function uploadAttachment(User $user, DocumentApproval $record): bool
    {
        return false;
    }

    public function deleteAttachment(User $user, DocumentApproval $record): bool
    {
        return false;
    }
}
