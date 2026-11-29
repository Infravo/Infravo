<?php

namespace App;

use App\Models\Asset;
use App\Models\Contract;
use App\Models\DeviceType;
use App\Models\ProcurementRequest;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class ProcurementInventory
{
    /** Provider placeholder of generated license contracts, in every language it may have been stored in. */
    private const array PROVIDER_PLACEHOLDERS = ['To be completed', 'Noch zu ergänzen'];

    public static function create(ProcurementRequest $request): void
    {
        foreach ($request->items()->get() as $item) {
            if (in_array($item->category, ['hardware', 'accessory'], true)) {
                for ($index = $item->assets()->count(); $index < intdiv($item->quantity_hundredths, 100); $index++) {
                    $asset = new Asset(['asset_tag' => 'BA-'.$item->id.'-'.($index + 1), 'name' => $item->description, 'category' => DeviceType::defaultCode($item->category === 'accessory' ? 'peripheral' : 'other'),
                        'status' => 'in_stock', 'purchase_cost_cents' => $item->unit_price_cents, 'purchased_on' => LocalDate::today()->toDateString(),
                        'assigned_to' => User::find($item->assigned_user_id)?->name, 'note' => __('From :number; please complete the inventory data.', ['number' => $request->number])]);
                    $asset->procurement_request_item_id = $item->id;
                    $asset->save();
                }
            }
            if (in_array($item->category, ['software', 'license'], true) && $item->contracts()->doesntExist()) {
                $contract = new Contract(['contract_number' => 'BA-'.$item->id, 'name' => $item->description, 'provider' => $item->vendor_name ?: __('To be completed'),
                    'type' => 'license', 'status' => 'draft', 'starts_on' => LocalDate::today()->toDateString(),
                    'ends_on' => $item->term_months ? now()->addMonthsNoOverflow($item->term_months)->toDateString() : null,
                    'billing_interval' => 'once', 'amount_cents' => $item->line_total_cents,
                    'note' => __(':number · License quantity: :quantity · Please check and activate the contract data.', ['number' => $request->number, 'quantity' => $item->quantity])]);
                $contract->procurement_request_item_id = $item->id;
                $contract->save();
            }
        }
    }

    public static function ensureComplete(ProcurementRequest $request, User $actor): void
    {
        foreach ($request->items()->get() as $item) {
            if ($item->received_hundredths < $item->quantity_hundredths) {
                throw ValidationException::withMessages(['status' => __('The goods receipt is not complete. Please reconcile with SAP.')]);
            }
            if (in_array($item->category, ['hardware', 'accessory'], true)) {
                $assets = $item->assets()->get();
                if ($assets->count() !== intdiv($item->quantity_hundredths, 100) || $assets->contains(fn (Asset $asset): bool => blank($asset->serial_number) || blank($asset->location) || str_starts_with($asset->asset_tag, 'BA-'))) {
                    throw ValidationException::withMessages(['status' => __('Please complete the asset tag, serial number and location of all delivered devices.')]);
                }
                foreach ($assets as $asset) {
                    Gate::forUser($actor)->authorize('view', $asset);
                }
            }
            if (in_array($item->category, ['software', 'license'], true)) {
                $contract = $item->contracts()->first();
                if ($contract === null || $contract->status !== 'active' || in_array($contract->provider, [...self::PROVIDER_PLACEHOLDERS, __('To be completed')], true)) {
                    throw ValidationException::withMessages(['status' => __('Please check and activate the generated license contracts.')]);
                }
                Gate::forUser($actor)->authorize('view', $contract);
            }
        }
    }
}
