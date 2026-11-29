<?php

namespace App\Policies;

use App\DocumentAccess;
use App\Models\InvoiceInboxItem;
use App\Models\User;

class InvoiceInboxItemPolicy
{
    public function viewAny(User $user): bool
    {
        return DocumentAccess::canReview($user);
    }

    public function view(User $user, InvoiceInboxItem $record): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, InvoiceInboxItem $record): bool
    {
        return $this->viewAny($user) && $record->document_approval_id === null;
    }

    public function delete(User $user, InvoiceInboxItem $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
