<?php

namespace App\Policies;

use App\Models\SupportTicket;
use App\Models\User;
use App\SupportAccess;

class SupportTicketPolicy
{
    public function viewAny(User $user): bool
    {
        return SupportAccess::isEmployee($user) || SupportAccess::canReadAll($user) || SupportAccess::isApprover($user);
    }

    public function view(User $user, SupportTicket $ticket): bool
    {
        return SupportAccess::canReadAll($user) || SupportAccess::canReviewApproval($user, $ticket)
            || (SupportAccess::isEmployee($user) && $ticket->requester_id === $user->id);
    }

    public function create(User $user): bool
    {
        return SupportAccess::canCreateOwn($user) || SupportAccess::canCreateInfravo($user);
    }

    public function update(User $user, SupportTicket $ticket): bool
    {
        return SupportAccess::canManage($user);
    }

    public function comment(User $user, SupportTicket $ticket): bool
    {
        return (SupportAccess::canManage($user) && $user->can('Comment:SupportTicket'))
            || (SupportAccess::isEmployee($user) && $ticket->requester_id === $user->id && $user->can('CommentOwn:SupportTicket'));
    }

    public function uploadAttachment(User $user, SupportTicket $ticket): bool
    {
        return $ticket->status !== 'closed' && $this->view($user, $ticket)
            && (SupportAccess::canManage($user) || (SupportAccess::isEmployee($user) && $ticket->requester_id === $user->id));
    }

    public function deleteAttachment(User $user, SupportTicket $ticket): bool
    {
        return SupportAccess::canManage($user);
    }

    public function delete(User $user, SupportTicket $ticket): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
