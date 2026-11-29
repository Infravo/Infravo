<?php

namespace App\Jobs;

use App\Models\ProcurementRequest;
use App\ProcurementStatus as S;
use App\Services\Sap\PurchaseRequestService;
use App\Services\Sap\ServiceLayerClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncProcurementFromSap implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 3;

    public int $uniqueFor = 600;

    public function __construct(public ?int $requestId = null)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) ($this->requestId ?? 'all');
    }

    public function handle(PurchaseRequestService $service): void
    {
        if (! ServiceLayerClient::enabled()) {
            return;
        }
        ProcurementRequest::whereIn('status', [S::SentToSap, S::Ordered, S::PartiallyReceived, S::Received])->whereNotNull('sap_request_doc_entry')
            ->when($this->requestId !== null, fn ($query) => $query->whereKey($this->requestId))->eachById(function (ProcurementRequest $request) use ($service): void {
                try {
                    $state = $service->fetchState($request);
                    DB::transaction(function () use ($request, $state): void {
                        $current = ProcurementRequest::lockForUpdate()->findOrFail($request->id);
                        if ($current->revision !== $request->revision || ! in_array($current->status, [S::SentToSap, S::Ordered, S::PartiallyReceived, S::Received], true)) {
                            return;
                        }
                        $current->recordSapState($state);
                    });
                } catch (Throwable) {
                    DB::transaction(fn () => ProcurementRequest::lockForUpdate()->findOrFail($request->id)->recordSapError());
                }
            });
    }
}
