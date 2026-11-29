<?php

namespace App\Services\Sap;

use App\Eur;
use App\Exceptions\SapException;
use App\LocalDate;
use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\ProcurementStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseRequestService
{
    public function __construct(private ServiceLayerClient $sap) {}

    /** @return array{DocEntry:int,DocNum:int}|null */
    public function findExisting(ProcurementRequest $request): ?array
    {
        $udf = $this->udfs()['infravo_id'];
        $rows = $this->sap->all('PurchaseRequests', ['$filter' => $udf." eq '".str_replace("'", "''", $request->number)."'", '$select' => 'DocEntry,DocNum,Cancelled']);
        if (count($rows) > 1 || ($rows !== [] && ($rows[0]['Cancelled'] ?? 'tNO') !== 'tNO')) {
            throw new SapException('SAP reference is ambiguous or was cancelled.', 422);
        }

        return $rows === [] ? null : $this->document($rows[0]);
    }

    /** @return array{DocEntry:int,DocNum:int} */
    public function create(ProcurementRequest $request): array
    {
        return DB::transaction(function () use ($request): array {
            $current = ProcurementRequest::lockForUpdate()->findOrFail($request->id);
            if (! in_array($current->status, [ProcurementStatus::Approved, ProcurementStatus::SapError], true)) {
                throw ValidationException::withMessages(['status' => __('Only currently approved orders may be sent to SAP.')]);
            }
            $current->ensureHardwareApproved();

            return $this->document($this->sap->post('PurchaseRequests', $this->payload($current)));
        }, 3);
    }

    private function document(array $data): array
    {
        if (! isset($data['DocEntry'], $data['DocNum']) || ! is_int($data['DocEntry']) || ! is_int($data['DocNum']) || $data['DocEntry'] < 1) {
            throw new SapException('SAP document reference is missing or invalid.');
        }

        return ['DocEntry' => $data['DocEntry'], 'DocNum' => $data['DocNum']];
    }

    private function udfs(): array
    {
        $udfs = config('procurement.sap.udf');
        foreach ($udfs as $name) {
            if (preg_match('/^U_[A-Za-z][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new SapException('Invalid SAP UDF configuration.', 422);
            }
        }

        return $udfs;
    }

    public function payload(ProcurementRequest $request): array
    {
        $items = $request->items()->get();
        $serviceLines = $items->filter(fn (ProcurementRequestItem $item): bool => blank($item->sap_item_code))->count();
        if ($items->isEmpty() || ($serviceLines > 0 && $serviceLines !== $items->count())) {
            throw new SapException('An SAP document requires either only item lines or only service lines.', 422);
        }
        $udf = $this->udfs();
        $approval = $request->statusLogs()->where('to_status', 'approved')->firstOrFail();
        $decisionName = $request->supportTicket?->approval_decided_by_name ?? $request->approval_decided_by_name;
        $decisionAt = $request->supportTicket?->approval_decided_at ?? $request->approval_decided_at;

        return ['DocType' => $serviceLines > 0 ? 'dDocument_Service' : 'dDocument_Items', 'DocCurrency' => 'EUR',
            'RequriedDate' => ($request->required_date ?? now()->addWeeks(2))->toDateString(), 'DocDate' => LocalDate::today()->toDateString(),
            'Comments' => mb_substr('Infravo '.$request->number.' · '.$request->title.' · '.$request->requester->name, 0, 254),
            $udf['infravo_id'] => $request->number, $udf['approved_by'] => mb_substr($decisionName ?? $approval->actor_name ?? 'IT', 0, 50), $udf['approved_at'] => ($decisionAt ?? $approval->created_at)->toDateString(),
            'DocumentLines' => $items->map(function (ProcurementRequestItem $item) use ($request): array {
                $line = ['Quantity' => Eur::decimal($item->quantity_hundredths), 'UnitPrice' => Eur::decimal($item->unit_price_cents),
                    'RequiredDate' => ($request->required_date ?? now()->addWeeks(2))->toDateString(), 'CostingCode' => $request->cost_center,
                    'ItemDescription' => mb_substr($item->description, 0, 100), 'FreeText' => mb_substr($item->offer_reference ?? '', 0, 100)];
                if (filled($item->sap_item_code)) {
                    $line['ItemCode'] = $item->sap_item_code;
                } else {
                    $line['AccountCode'] = $item->sap_gl_account ?: config('procurement.sap.default_gl_account');
                    if (blank($line['AccountCode'])) {
                        throw new SapException('SAP G/L account is missing.', 422);
                    }
                }
                if (filled($item->sap_vendor_code)) {
                    $line['LineVendor'] = $item->sap_vendor_code;
                }

                return $line;
            })->all()];
    }

    /** @return array{cancelled:bool,orders:array<int,array{DocEntry:int,DocNum:int}>,received:array<int,int>} */
    public function fetchState(ProcurementRequest $request): array
    {
        $pr = $this->sap->get('PurchaseRequests('.(int) $request->sap_request_doc_entry.')', ['$select' => 'DocEntry,DocumentStatus,Cancelled']);
        $udf = $this->udfs()['infravo_id'];
        $orders = $this->sap->all('PurchaseOrders', ['$filter' => $udf." eq '".str_replace("'", "''", $request->number)."' and Cancelled eq 'tNO'", '$select' => 'DocEntry,DocNum,DocumentLines']);
        $orderLines = [];
        $linkedOrders = [];
        foreach ($orders as $order) {
            foreach ($order['DocumentLines'] ?? [] as $line) {
                if ((int) ($line['BaseType'] ?? -1) === 1470000113 && (int) ($line['BaseEntry'] ?? -1) === (int) $request->sap_request_doc_entry) {
                    $orderLines[$order['DocEntry'].':'.$line['LineNum']] = (int) $line['BaseLine'];
                    $linkedOrders[$order['DocEntry']] = $this->document($order);
                }
            }
        }
        $received = [];
        if ($orderLines !== []) {
            $receiptLines = [];
            foreach ($this->sap->all('PurchaseDeliveryNotes', ['$filter' => "Cancelled eq 'tNO'", '$select' => 'DocEntry,DocumentLines']) as $receipt) {
                foreach ($receipt['DocumentLines'] ?? [] as $line) {
                    $key = ($line['BaseEntry'] ?? -1).':'.($line['BaseLine'] ?? -1);
                    if ((int) ($line['BaseType'] ?? -1) !== 22 || ! isset($orderLines[$key])) {
                        continue;
                    }
                    $target = $orderLines[$key];
                    $quantity = Eur::parse($line['Quantity'], 'sap_quantity');
                    $received[$target] = ($received[$target] ?? 0) + $quantity;
                    $receiptLines[$receipt['DocEntry'].':'.$line['LineNum']] = ['target' => $target, 'quantity' => $quantity];
                }
            }
            foreach ($this->sap->all('PurchaseReturns', ['$filter' => "Cancelled eq 'tNO'", '$select' => 'DocEntry,DocumentLines']) as $return) {
                foreach ($return['DocumentLines'] ?? [] as $line) {
                    $key = ($line['BaseEntry'] ?? -1).':'.($line['BaseLine'] ?? -1);
                    if ((int) ($line['BaseType'] ?? -1) !== 20 || ! isset($receiptLines[$key])) {
                        continue;
                    }
                    $original = $receiptLines[$key];
                    $received[$original['target']] -= min($original['quantity'], Eur::parse($line['Quantity'], 'sap_quantity'));
                }
            }
        }

        return ['cancelled' => ($pr['Cancelled'] ?? '') === 'tYES', 'orders' => array_values($linkedOrders), 'received' => $received];
    }
}
