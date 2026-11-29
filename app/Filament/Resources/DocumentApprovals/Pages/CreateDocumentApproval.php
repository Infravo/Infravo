<?php

namespace App\Filament\Resources\DocumentApprovals\Pages;

use App\DomainAccess;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use App\InvoiceIntake;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\Supplier;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

class CreateDocumentApproval extends CreateRecord
{
    protected static string $resource = DocumentApprovalResource::class;

    #[Locked]
    public ?int $inboxItemId = null;

    public function mount(): void
    {
        parent::mount();
        if (request()->has('inbox_item_id')) {
            $id = request()->query('inbox_item_id');
            abort_unless(is_scalar($id) && ctype_digit((string) $id), 404);
            $item = InvoiceInboxItem::findOrFail($id);
            Gate::authorize('update', $item);
            $this->inboxItemId = $item->id;
            $data = Arr::only($item->suggested_data ?? [], ['supplier_name', 'reference', 'issued_on', 'payment_due_on', 'net_eur', 'gross_eur', 'source_currency', 'service_on']);
            if (DomainAccess::canRead(Supplier::class) && filled($data['supplier_name'] ?? null)) {
                $supplier = Supplier::where('name', $data['supplier_name'])->first();
                if ($supplier !== null && Gate::allows('view', $supplier)) {
                    $data['supplier_id'] = $supplier->id;
                }
            }
            if (($data['source_currency'] ?? 'EUR') !== 'EUR') {
                $data['source_net_eur'] = $data['net_eur'] ?? null;
                $data['source_gross_eur'] = $data['gross_eur'] ?? null;
                unset($data['net_eur'], $data['gross_eur']);
            }
            $this->form->fill([...$data, 'type' => ($item->suggested_data['credit_note'] ?? false) ? 'credit_note' : 'invoice',
                'title' => __(($item->suggested_data['credit_note'] ?? false) ? 'Credit note · :name' : 'Invoice · :name', ['name' => $data['supplier_name'] ?? $item->original_filename]), 'expected_revision' => 1]);
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        return $this->inboxItemId !== null
            ? app(InvoiceIntake::class)->convert(auth()->user(), InvoiceInboxItem::findOrFail($this->inboxItemId), $data)
            : DocumentApproval::open(auth()->user(), $data, $data['original_file']);
    }

    protected function getRedirectUrl(): string
    {
        return DocumentApprovalResource::getUrl('view', ['record' => $this->record]);
    }
}
