<?php

namespace App;

use App\Models\Department;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvoiceReview
{
    /** @return array<string,mixed> */
    public function defaults(User $actor, InvoiceInboxItem $item): array
    {
        Gate::forUser($actor)->authorize('update', $item);
        $data = Arr::only($item->suggested_data ?? [], ['supplier_name', 'reference', 'net_eur', 'gross_eur', 'source_currency', 'issued_on', 'payment_due_on', 'service_on']);
        if (($data['source_currency'] ?? 'EUR') !== 'EUR') {
            $data['source_net_eur'] = $data['net_eur'] ?? null;
            $data['source_gross_eur'] = $data['gross_eur'] ?? null;
            unset($data['net_eur'], $data['gross_eur']);
        }
        $suggestion = app(InvoiceRouting::class)->suggest($item, $actor);

        return [...$data, 'source_currency' => $data['source_currency'] ?? 'EUR',
            'type' => ($item->suggested_data['credit_note'] ?? false) ? 'credit_note' : 'invoice',
            'approval_target' => ($suggestion['department_id'] ?? null) !== null ? 'department' : 'person',
            'department_id' => $suggestion['department_id'] ?? null, 'approver_id' => $suggestion['approver_id'] ?? null,
            'cost_center' => $suggestion['cost_center'] ?? null, 'remember_assignment' => true];
    }

    /** @param array<string,mixed> $data */
    public function request(User $actor, InvoiceInboxItem $item, array $data, string $originalHash, ?int $primaryFileId): DocumentApproval
    {
        return DB::transaction(function () use ($actor, $item, $data, $originalHash, $primaryFileId): DocumentApproval {
            $actor = $actor->fresh();
            $item = InvoiceInboxItem::lockForUpdate()->findOrFail($item->id);
            Gate::forUser($actor)->authorize('update', $item);
            Gate::forUser($actor)->authorize('create', DocumentApproval::class);
            if ($item->isExtracting() || $item->status === 'ignored' || ! hash_equals($item->sha256, $originalHash)
                || $item->primary_file_id !== $primaryFileId) {
                throw ValidationException::withMessages(['reference' => __('The inbox item has been changed in the meantime or is being read. Please open the form again.')]);
            }
            $values = Validator::make($data, [
                'approval_target' => ['required', Rule::in(['person', 'department'])],
                'department_id' => ['nullable', 'required_if:approval_target,department', 'integer', 'exists:departments,id'],
                'approver_id' => ['nullable', 'required_if:approval_target,person', 'integer', 'exists:users,id'],
                'type' => ['required', Rule::in(['invoice', 'credit_note'])],
                'remember_assignment' => ['sometimes', 'boolean'], 'note' => ['nullable', 'string', 'max:5000'],
            ])->validate();
            $department = $values['approval_target'] === 'department'
                ? Department::lockForUpdate()->findOrFail($values['department_id']) : null;
            if ($department !== null && ! $department->active) {
                throw ValidationException::withMessages(['department_id' => __('Please choose an active department.')]);
            }
            $data = Arr::only($data, ['supplier_name', 'reference', 'cost_center', 'net_eur', 'gross_eur', 'source_currency',
                'source_net_eur', 'source_gross_eur', 'exchange_rate', 'issued_on', 'payment_due_on', 'service_on']);
            $data['type'] = $values['type'];
            $data['title'] = __($values['type'] === 'credit_note' ? 'Credit note · :name' : 'Invoice · :name', ['name' => $data['reference'] ?? '']);
            $data['department_id'] = $department?->id;
            $data['approver_id'] = $department !== null ? $department->approver_id : $values['approver_id'];
            if ($data['approver_id'] === null) {
                throw ValidationException::withMessages(['department_id' => __('No approver has been set for this department yet.')]);
            }
            $amounts = new DocumentApproval($data);
            app(InvoiceAccounting::class)->normalize($amounts);
            $approver = User::with('jobTitle')->find($data['approver_id']);
            if ($approver === null || ! DocumentAccess::canCover($approver, (int) $amounts->net_cents, [$actor->id])) {
                throw ValidationException::withMessages([$department === null ? 'approver_id' : 'department_id' => __('The approver needs sufficient permission and a matching net limit; self-approval is not possible.')]);
            }
            if (DomainAccess::canRead(Supplier::class)) {
                $supplier = Supplier::where('name', $data['supplier_name'] ?? '')->first();
                if ($supplier !== null && Gate::forUser($actor)->allows('view', $supplier)) {
                    $data['supplier_id'] = $supplier->id;
                }
            }
            $document = app(InvoiceIntake::class)->convert($actor, $item, $data);
            $document->submitForApproval($actor, $values['note'] ?? null, $document->revision);
            $item->refresh()->update(['department_id' => $department?->id, 'suggested_approver_id' => $document->approver_id, 'routing_rule_id' => null]);
            if ($values['remember_assignment'] ?? true) {
                $rule = app(InvoiceRouting::class)->remember($actor, $item, $document);
                $item->update(['routing_rule_id' => $rule->id]);
            }

            return $document;
        });
    }
}
