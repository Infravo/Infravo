<?php

namespace App;

use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\ContractCharge;
use App\Models\DocumentApproval;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class InvoiceAccounting
{
    public function normalize(DocumentApproval $document): void
    {
        if ($document->source_currency === 'EUR') {
            $document->source_net_cents = null;
            $document->source_gross_cents = null;
            $document->exchange_rate = null;
        } else {
            Validator::make($document->getAttributes(), [
                'source_net_cents' => ['required', 'integer', 'between:1,'.Eur::MAX_CENTS],
                'source_gross_cents' => ['required', 'integer', 'gte:source_net_cents', 'max:'.Eur::MAX_CENTS],
                'exchange_rate' => ['required', 'regex:/^\d{1,7}(\.\d{1,8})?$/', 'numeric', 'gt:0', 'max:1000000'],
            ])->validate();
            foreach (['net', 'gross'] as $kind) {
                $value = bcadd(bcmul((string) $document->{'source_'.$kind.'_cents'}, (string) $document->exchange_rate, 8), '0.5', 0);
                if (bccomp($value, (string) Eur::MAX_CENTS) > 0 || bccomp($value, '1') < 0) {
                    throw ValidationException::withMessages(['exchange_rate' => __('The converted EUR amount is outside the permitted range.')]);
                }
                $document->{$kind.'_cents'} = (int) $value;
            }
        }
        $allocations = $document->budget_allocations ?? [];
        if (is_string($allocations)) {
            $allocations = json_decode($allocations, true);
        }
        Validator::make(['allocations' => $allocations], [
            'allocations' => ['array', 'max:50'], 'allocations.*' => ['array:budget_line_id,contract_charge_id,amount_eur,amount_cents'],
            'allocations.*.budget_line_id' => ['required', 'integer', 'exists:budget_lines,id'],
            'allocations.*.contract_charge_id' => ['nullable', 'integer', 'exists:contract_charges,id'],
        ])->validate();
        $document->budget_allocations = array_values(array_map(function (array $allocation): array {
            $amount = array_key_exists('amount_eur', $allocation) ? Eur::parse($allocation['amount_eur'], 'budget_allocations') : ($allocation['amount_cents'] ?? null);
            Validator::make(['budget_allocations' => $amount], ['budget_allocations' => ['required', 'integer', 'between:1,'.Eur::MAX_CENTS]])->validate();

            return ['budget_line_id' => (int) $allocation['budget_line_id'],
                'contract_charge_id' => filled($allocation['contract_charge_id'] ?? null) ? (int) $allocation['contract_charge_id'] : null,
                'amount_cents' => (int) $amount, 'amount_eur' => Eur::decimal((int) $amount)];
        }, $allocations));
    }

    public function validate(DocumentApproval $document, User $actor): void
    {
        $basis = null;
        $sum = 0;
        $charges = [];
        foreach ($document->budget_allocations ?? [] as $allocation) {
            if ($document->type === 'offer') {
                throw ValidationException::withMessages(['budget_allocations' => __('Quotes do not create actual expenses yet.')]);
            }
            Validator::make(['service_on' => $document->service_on], ['service_on' => ['required', 'date_format:Y-m-d']])->validate();
            $line = BudgetLine::with('budget')->lockForUpdate()->findOrFail($allocation['budget_line_id']);
            Gate::forUser($actor)->authorize('view', $line);
            if ($line->budget->amount_basis === 'unspecified' || ($basis !== null && $basis !== $line->budget->amount_basis)) {
                throw ValidationException::withMessages(['budget_allocations' => __('Please use budgets with the same explicitly set net or gross basis.')]);
            }
            $basis = $line->budget->amount_basis;
            if ($line->budget->year !== (int) substr($document->service_on, 0, 4)) {
                throw ValidationException::withMessages(['service_on' => __('The service date must be in the year of the assigned budget.')]);
            }
            if ($document->contract_id !== null && $line->contract_id !== null && (int) $line->contract_id !== (int) $document->contract_id) {
                throw ValidationException::withMessages(['budget_allocations' => __('The budget line and document must belong to the same contract.')]);
            }
            if ($allocation['contract_charge_id'] !== null) {
                $charge = ContractCharge::lockForUpdate()->findOrFail($allocation['contract_charge_id']);
                if ($document->type === 'credit_note' || $charge->status !== 'scheduled' || (int) $charge->budget_line_id !== $line->id
                    || ($document->contract_id !== null && (int) $charge->contract_id !== (int) $document->contract_id)
                    || $document->service_on < $charge->period_start || $document->service_on > $charge->period_end
                    || in_array($charge->id, $charges, true)) {
                    throw ValidationException::withMessages(['budget_allocations' => __('The contract period does not match the budget line or the service date, or was assigned more than once.')]);
                }
                $expense = $charge->expense()->lockForUpdate()->first();
                if ($expense !== null && ($expense->status === 'cancelled' || ($expense->document_approval_id !== null && (int) $expense->document_approval_id !== $document->id))) {
                    throw ValidationException::withMessages(['budget_allocations' => __('This period has already been cancelled or assigned to another invoice.')]);
                }
                if ($expense?->status === 'confirmed' && $expense->amount_cents !== $allocation['amount_cents']) {
                    throw ValidationException::withMessages(['budget_allocations' => __('The amount of this period is already confirmed. Please check the existing booking.')]);
                }
                $charges[] = $charge->id;
            }
            $sum += $allocation['amount_cents'];
        }
        if ($basis !== null && $sum !== ($basis === 'net' ? $document->net_cents : $document->gross_cents)) {
            throw ValidationException::withMessages(['budget_allocations' => __('The total of the budget allocations must equal the full document amount on the chosen budget basis.')]);
        }
    }

    public function post(DocumentApproval $document, User $actor): void
    {
        if ($document->type === 'offer' || empty($document->budget_allocations)) {
            return;
        }
        abort_unless(DocumentAccess::canReview($actor->fresh()) && in_array($document->status, ['handed_over', 'completed'], true), 403);
        $document->ensureApprovalValid();
        DB::transaction(function () use ($document, $actor): void {
            $this->validate($document, $actor);
            foreach ($document->budget_allocations as $index => $allocation) {
                $key = $document->id.':'.$index;
                if (BudgetExpense::where('document_allocation_key', $key)->exists()) {
                    continue;
                }
                $charge = $allocation['contract_charge_id'] === null ? null : ContractCharge::lockForUpdate()->findOrFail($allocation['contract_charge_id']);
                $expense = $charge?->expense()->lockForUpdate()->first() ?? new BudgetExpense;
                $expense->fill(['budget_line_id' => $allocation['budget_line_id'], 'name' => $document->title,
                    'spent_on' => $charge?->period_start ?? $document->service_on, 'amount_cents' => $allocation['amount_cents'],
                    'status' => 'confirmed', 'kind' => $document->type === 'credit_note' ? 'credit' : 'expense',
                    'due_on' => $document->payment_due_on, 'reference' => $document->reference]);
                $expense->forceFill(['document_approval_id' => $document->id, 'document_allocation_key' => $key, 'contract_charge_id' => $charge?->id]);
                $expense->save();
            }
        });
    }
}
