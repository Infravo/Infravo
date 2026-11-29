<?php

namespace App;

use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\ContractRate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContractBilling
{
    /** @return list<array{period_start:string,period_end:string,due_on:string,expected_cents:int,price_snapshot:array<string,mixed>}> */
    public function plan(Contract $contract, int $year): array
    {
        if ($year < 2000 || $year > 2100 || $contract->status === 'draft') {
            return [];
        }
        $anchor = CarbonImmutable::parse($contract->billing_anchor_on ?: $contract->starts_on);
        $end = $contract->ends_on === null ? CarbonImmutable::create($year, 12, 31) : CarbonImmutable::parse($contract->ends_on);
        $months = match ($contract->billing_interval) {
            'monthly' => 1, 'quarterly' => 3, 'yearly' => 12, default => 0
        };
        $rates = $contract->rates()->orderByDesc('effective_on')->get();
        $result = [];
        $firstIndex = $months === 0 ? 0 : max(0, intdiv(max(0, ($year - $anchor->year) * 12 - $anchor->month), $months));
        for ($index = $firstIndex; ; $index++) {
            $start = $months === 0 ? $anchor : $anchor->addMonthsNoOverflow($index * $months);
            if ($start->year > $year || $start->greaterThan($end)) {
                break;
            }
            $periodEnd = $months === 0 ? $start : $anchor->addMonthsNoOverflow(($index + 1) * $months)->subDay()->min($end);
            if ($start->year === $year) {
                $rate = $rates->first(fn (ContractRate $rate): bool => $rate->effective_on <= $start->toDateString());
                $price = $rate === null ? ['cost_model' => 'fixed', 'base_cents' => $contract->amount_cents, 'unit_cents' => 0, 'quantity' => 0]
                    : $rate->only(['id', 'effective_on', 'cost_model', 'base_cents', 'unit_cents', 'quantity']);
                $amount = $rate?->totalCents() ?? $contract->amount_cents;
                $due = ($contract->payment_timing === 'arrears' ? $periodEnd->addDay() : $start)->addDays($contract->payment_offset_days ?? 0);
                $result[] = ['period_start' => $start->toDateString(), 'period_end' => $periodEnd->toDateString(),
                    'due_on' => $due->toDateString(), 'expected_cents' => $amount, 'price_snapshot' => $price];
            }
            if ($months === 0) {
                break;
            }
        }

        return $result;
    }

    public function synchronize(BudgetLine $line, ?CarbonImmutable $asOf = null): int
    {
        $asOf ??= CarbonImmutable::today(config('app.timezone'));

        return DB::transaction(function () use ($line, $asOf): int {
            $line = BudgetLine::lockForUpdate()->findOrFail($line->id);
            $contract = $line->contract()->lockForUpdate()->first();
            $periods = $contract !== null && $contract->automatic_expenses ? $this->plan($contract, $line->budget->year) : [];
            $active = [];
            $created = 0;
            foreach ($periods as $period) {
                $charge = ContractCharge::firstOrNew(['contract_id' => $contract->id, 'period_start' => $period['period_start']]);
                if ($charge->exists && (int) $charge->budget_line_id !== $line->id) {
                    throw ValidationException::withMessages(['contract_id' => __('This contract is already assigned to another budget line for the service year.')]);
                }
                $active[] = $period['period_start'];
                $expense = $charge->exists ? $charge->expense()->first() : null;
                if ($expense !== null && $expense->status !== 'expected') {
                    continue;
                }
                $charge->fill([...$period, 'budget_line_id' => $line->id, 'status' => 'scheduled'])->save();
                if ($period['expected_cents'] === 0) {
                    $expense?->update(['status' => 'cancelled']);

                    continue;
                }
                if ($expense !== null || ($period['due_on'] <= $asOf->toDateString() && $period['expected_cents'] > 0)) {
                    $expense ??= new BudgetExpense;
                    $isNew = ! $expense->exists;
                    $expense->fill(['budget_line_id' => $line->id, 'name' => $contract->name.' · '.CarbonImmutable::parse($period['period_start'])->format('m/Y'),
                        'spent_on' => $period['period_start'], 'amount_cents' => $period['expected_cents'], 'status' => 'expected', 'due_on' => $period['due_on']]);
                    $expense->contract_charge_id = $charge->id;
                    $expense->save();
                    $created += (int) $isNew;
                }
            }
            foreach ($line->charges()->where('status', 'scheduled')->whereNotIn('period_start', $active)->get() as $charge) {
                if ($charge->expense()->where('status', 'confirmed')->exists()) {
                    continue;
                }
                $charge->update(['status' => 'cancelled']);
                $charge->expense()->where('status', 'expected')->get()->each(fn (BudgetExpense $expense) => $expense->update(['status' => 'cancelled']));
            }

            return $created;
        }, 3);
    }

    public function synchronizeAll(?CarbonImmutable $asOf = null): int
    {
        $created = 0;
        BudgetLine::whereNotNull('contract_id')->eachById(function (BudgetLine $line) use ($asOf, &$created): void {
            $created += $this->synchronize($line, $asOf);
        });

        return $created;
    }
}
