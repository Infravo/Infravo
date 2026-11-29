<?php

namespace App;

use App\Models\DocumentApproval;
use App\Models\DocumentReminder;
use App\Models\User;
use App\Notifications\DocumentApprovalNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class DocumentWorkflow
{
    public static function notify(DocumentApproval $record, User $recipient, string $kind): void
    {
        if (Gate::forUser($recipient)->allows('view', $record)) {
            $recipient->notify(new DocumentApprovalNotification($record->id, $record->revision, $record->status, $kind));
        }
    }

    public static function notifyParticipants(DocumentApproval $record, string $kind, ?int $except = null): void
    {
        User::whereIn('id', array_unique(array_filter([$record->created_by_id, $record->reviewer_id, $record->approver_id, $record->accountant_id])))
            ->where('id', '!=', $except ?? 0)->each(fn (User $user) => self::notify($record, $user, $kind));
    }

    public static function remind(): void
    {
        DocumentApproval::whereIn('status', ['draft', 'awaiting_approval', 'approved'])->eachById(function (DocumentApproval $document): void {
            DB::transaction(function () use ($document): void {
                $record = DocumentApproval::lockForUpdate()->findOrFail($document->id);
                if ($record->isExpired()) {
                    $record->expire();

                    return;
                }
                if ($record->status !== 'awaiting_approval') {
                    return;
                }
                $today = CarbonImmutable::now(config('documents.timezone'))->startOfDay();
                $due = CarbonImmutable::parse($record->deadline(), config('documents.timezone'))->startOfDay();
                $approver = $record->approver()->with('jobTitle')->first();
                if ($approver === null || ! $record->canDecide($approver)) {
                    foreach (User::whereIn('id', array_filter([$record->created_by_id, $record->reviewer_id]))->get() as $user) {
                        self::sendReminder($record, $user, 'approval_blocked', $today->toDateString());
                    }

                    return;
                }
                $kind = null;
                $days = (int) $today->diffInDays($due, false);
                if ($days < 0) {
                    $kind = 'overdue';
                } elseif ($days === 0) {
                    $kind = 'last_day';
                } elseif ($days <= 1) {
                    $kind = 'deadline_one';
                } elseif ($days <= 3) {
                    $kind = 'deadline_three';
                } elseif ($today->gte(CarbonImmutable::parse($record->review_due_on, config('documents.timezone')))) {
                    $kind = 'review_due';
                } elseif ($record->approval_requested_at !== null
                    && $today->gte(CarbonImmutable::instance($record->approval_requested_at)->setTimezone(config('documents.timezone'))->addWeekdays(config('documents.first_reminder_business_days'))->startOfDay())) {
                    $kind = 'reminder';
                }
                if ($kind === null) {
                    return;
                }
                self::sendReminder($record, $approver, $kind, $today->toDateString());
                if (in_array($kind, ['last_day', 'overdue'], true)) {
                    foreach (User::whereIn('id', array_filter([$record->created_by_id, $record->reviewer_id]))->get() as $user) {
                        self::sendReminder($record, $user, $kind, $today->toDateString());
                    }
                }
            });
        });
    }

    private static function sendReminder(DocumentApproval $record, User $user, string $kind, string $today): void
    {
        if (! Gate::forUser($user)->allows('view', $record)) {
            return;
        }
        if (DocumentReminder::where('document_approval_id', $record->id)->where('revision', $record->revision)
            ->where('recipient_id', $user->id)->where('sent_on', $today)->exists()) {
            return;
        }
        DocumentReminder::create(['document_approval_id' => $record->id, 'revision' => $record->revision,
            'recipient_id' => $user->id, 'kind' => $kind, 'sent_on' => $today]);
        self::notify($record, $user, $kind);
    }
}
