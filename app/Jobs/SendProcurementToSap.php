<?php

namespace App\Jobs;

use App\Exceptions\SapException;
use App\Models\ProcurementRequest;
use App\ProcurementStatus as S;
use App\Services\Sap\PurchaseRequestService;
use App\Services\Sap\ServiceLayerClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SendProcurementToSap implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 80;

    public int $uniqueFor = 7200;

    public function __construct(public int $requestId)
    {
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->requestId;
    }

    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(PurchaseRequestService $service): void
    {
        if (! ServiceLayerClient::enabled()) {
            return;
        }
        Cache::lock('procurement:sap:'.$this->requestId, 100)->block(5, function () use ($service): void {
            DB::transaction(function () use ($service): void {
                $request = ProcurementRequest::lockForUpdate()->find($this->requestId);
                if ($request === null || ! in_array($request->status, [S::Approved, S::SapError], true)) {
                    return;
                }
                try {
                    $request->ensureHardwareApproved();
                    $document = $service->findExisting($request) ?? $service->create($request);
                } catch (SapException $exception) {
                    if (! $exception->isClientError()) {
                        throw $exception;
                    }
                    $request->recordSapError();

                    return;
                } catch (ValidationException) {
                    $request->recordSapError();

                    return;
                }
                $request->recordSapSubmission($document);
            });
        });
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $request = ProcurementRequest::lockForUpdate()->find($this->requestId);
            if ($request !== null && in_array($request->status, [S::Approved, S::SapError], true)) {
                $request->recordSapError();
            }
        });
    }
}
