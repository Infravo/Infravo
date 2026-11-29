<?php

namespace App;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ProcurementStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case InReview = 'in_review';
    case ChangesRequested = 'changes_requested';
    case PendingApproval = 'pending_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case SentToSap = 'sent_to_sap';
    case SapError = 'sap_error';
    case Ordered = 'ordered';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** @return array<self> */
    public function transitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::InReview, self::Cancelled],
            self::InReview => [self::PendingApproval, self::Approved, self::ChangesRequested, self::Rejected],
            self::ChangesRequested => [self::Submitted, self::Cancelled],
            self::PendingApproval => [self::Approved, self::ChangesRequested, self::Rejected],
            self::Approved => [self::SentToSap, self::SapError],
            self::SapError => [self::SentToSap],
            self::SentToSap => [self::Ordered, self::Cancelled],
            self::Ordered => [self::PartiallyReceived, self::Received],
            self::PartiallyReceived => [self::Received], self::Received => [self::PartiallyReceived, self::Completed], default => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->transitions(), true);
    }

    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::ChangesRequested], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => __('Draft'), self::Submitted => __('Submitted'), self::InReview => __('IT review'),
            self::ChangesRequested => __('Query'), self::PendingApproval => __('Awaiting approval'),
            self::Approved => __('Released'), self::Rejected => __('Rejected'), self::SentToSap => __('Sent to purchasing'),
            self::SapError => __('SAP error'), self::Ordered => __('Ordered'), self::PartiallyReceived => __('Partially delivered'),
            self::Received => __('Delivered'), self::Completed => __('Completed'), self::Cancelled => __('Cancelled'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft, self::Cancelled => 'gray', self::Submitted, self::InReview => 'info',
            self::ChangesRequested, self::PendingApproval => 'warning', self::Received, self::Completed => 'success',
            self::Rejected, self::SapError => 'danger', default => 'primary',
        };
    }
}
