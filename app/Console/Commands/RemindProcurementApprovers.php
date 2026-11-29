<?php

namespace App\Console\Commands;

use App\ApplicationSettings;
use App\Models\ProcurementRequest;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\ProcurementAccess;
use App\ProcurementStatus as S;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RemindProcurementApprovers extends Command
{
    protected $signature = 'procurement:remind';

    protected $description = 'Reminds assigned people of pending order approvals';

    public function handle(): int
    {
        app(ApplicationSettings::class)->apply();
        ProcurementRequest::where(fn ($query) => $query->where('status', S::PendingApproval)->orWhere('approval_status', 'pending'))->eachById(function (ProcurementRequest $request): void {
            DB::transaction(function () use ($request): void {
                $current = ProcurementRequest::lockForUpdate()->findOrFail($request->id);
                if ($current->approval_status === 'pending' && ($current->status->isEditable() || in_array($current->status, [S::Approved, S::SapError], true))) {
                    $approver = $current->approver;
                    if ($approver !== null && $current->canDecideOrderApproval($approver) && $current->approval_requested_at !== null
                        && $current->approval_requested_at->lte(now()->subDays(config('procurement.approval_reminder_days')))
                        && ($current->approval_reminded_at === null || $current->approval_reminded_at->lte(now()->subDay()))) {
                        $current->notifyOrderApprover();
                        ProcurementRequest::whereKey($current->id)->update(['approval_reminded_at' => now()]);
                    }

                    return;
                }
                $since = $current->statusLogs()->where('to_status', S::PendingApproval)->value('created_at');
                if ($current->status !== S::PendingApproval || $since === null || now()->subDays(config('procurement.approval_reminder_days'))->lt($since)
                    || ($current->approval_reminded_at !== null && $current->approval_reminded_at->gt(now()->subDay()))) {
                    return;
                }
                foreach (User::with(['roles.permissions', 'permissions'])->get() as $user) {
                    if (ProcurementAccess::canApprove($user) && ! in_array($user->id, [$current->requester_id, $current->created_by_id, $current->reviewer_id], true)) {
                        $user->notify(new ProcurementNotification($current->id, $current->revision, $current->number, $current->title, __('Reminder: managing director approval required')));
                    }
                }
                ProcurementRequest::whereKey($current->id)->update(['approval_reminded_at' => now()]);
            });
        });

        return self::SUCCESS;
    }
}
