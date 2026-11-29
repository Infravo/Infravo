<?php

namespace App\Listeners;

use App\Events\ProcurementStatusChanged;
use App\Jobs\SendProcurementToSap;
use App\Models\ProcurementRequest;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use App\ProcurementAccess;
use App\ProcurementStatus as S;
use App\Services\Sap\ServiceLayerClient;
use Illuminate\Support\Facades\Gate;

class HandleProcurementStatusChange
{
    public function handle(ProcurementStatusChanged $event): void
    {
        $request = ProcurementRequest::find($event->requestId);
        if ($request === null || $request->revision !== $event->revision) {
            return;
        }
        if ($event->to === S::Approved && ServiceLayerClient::enabled()) {
            SendProcurementToSap::dispatch($request->id);
        }
        $users = User::with(['roles.permissions', 'permissions'])->get()->filter(fn (User $user): bool => $user->id !== $event->actorId && Gate::forUser($user)->allows('view', $request)
            && match ($event->to) {
                S::Submitted, S::SapError, S::Received => ProcurementAccess::canReview($user),
                S::PendingApproval => ProcurementAccess::canApprove($user) && ! in_array($user->id, [$request->requester_id, $request->created_by_id, $request->reviewer_id], true),
                default => $user->id === $request->requester_id,
            });
        foreach ($users as $user) {
            $user->notify(new ProcurementNotification($request->id, $request->revision, $request->number, $request->title, $event->to->getLabel()));
        }
    }
}
