<?php

namespace App\Filament;

use App\ContractBilling;
use App\Eur;
use App\LocalDate;
use App\Locales;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ContractRate;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ContractBillingActions
{
    public static function synchronize(Contract $contract): void
    {
        Gate::authorize('update', $contract);
        Gate::authorize('create', BudgetExpense::class);
        foreach ($contract->budgetLines()->get() as $line) {
            Gate::authorize('view', $line);
            foreach ($line->expenses()->where('status', 'expected')->get() as $expense) {
                Gate::authorize('update', $expense);
            }
            app(ContractBilling::class)->synchronize($line);
        }
    }

    public static function refresh(): Action
    {
        return Action::make('synchronizeBilling')->label(__('Update payment schedule'))->icon('heroicon-o-arrow-path')->color('gray')
            ->visible(fn (Contract $record): bool => $record->automatic_expenses && Gate::allows('update', $record) && Gate::allows('create', BudgetExpense::class))
            ->action(function (Contract $record): void {
                self::synchronize($record);
                Notification::make()->title(__('Payment schedule updated'))->success()->send();
            });
    }

    public static function budget(): Action
    {
        return Action::make('createContractBudget')->label(__('Create budget line'))->icon('heroicon-o-calculator')->color('gray')
            ->visible(fn (Contract $record): bool => Gate::allows('view', $record) && Gate::allows('create', BudgetLine::class))
            ->schema([
                Select::make('budget_id')->label(__('Annual budget'))->options(fn (): array => Budget::orderByDesc('year')->get()->filter(fn (Budget $budget): bool => Gate::allows('view', $budget))->pluck('name', 'id')->all())->searchable()->preload()->required()->live(),
                Text::make(fn (Get $get, Contract $record): string => ($budget = Budget::find($get('budget_id'))) === null ? __('Select the annual budget for the plan calculation.') : __('Contract plan :year: :amount · :basis. Contract amounts must match this amount basis.', ['year' => $budget->year, 'amount' => Eur::format($record->plannedCostForYear($budget->year)), 'basis' => __(Budget::AMOUNT_BASES[$budget->amount_basis])])),
                TextInput::make('code')->label(__('Line code'))->required()->maxLength(80),
            ])->action(function (Contract $record, array $data): void {
                Gate::authorize('view', $record);
                Gate::authorize('create', BudgetLine::class);
                $budget = Budget::findOrFail($data['budget_id']);
                Gate::authorize('view', $budget);
                DB::transaction(function () use ($record, $data, $budget): void {
                    BudgetLine::create(['budget_id' => $budget->id, 'contract_id' => $record->id, 'code' => $data['code'],
                        'name' => $record->name, 'category' => match ($record->type) {
                            'subscription', 'license' => 'software',
                            'hardware_license' => 'hardware',
                            default => 'services',
                        },
                        'planned_cents' => $record->plannedCostForYear($budget->year)]);
                });
                if (Gate::allows('update', $record) && Gate::allows('create', BudgetExpense::class)) {
                    self::synchronize($record);
                }
                Notification::make()->title(__('Budget line with contract plan created'))->success()->send();
            });
    }

    public static function rate(): Action
    {
        return Action::make('addPriceVersion')->label(__('New price version'))->icon('heroicon-o-currency-euro')->color('gray')
            ->visible(fn (Contract $record): bool => Gate::allows('update', $record))
            ->schema([
                OperationsForms::date('effective_on')->label(__('Valid for periods from'))->default(fn () => LocalDate::today())->required(),
                Select::make('cost_model')->label(__('Cost model'))->options(Locales::labels(ContractRate::COST_MODELS))->default('fixed')->required()->live(),
                OperationsForms::money('base_eur', __('Base price / estimate'))->default('0.00'),
                OperationsForms::money('unit_eur', __('Price per license'))->default('0.00')->visible(fn (Get $get): bool => $get('cost_model') === 'per_seat'),
                TextInput::make('quantity')->label(__('Number of licenses'))->integer()->minValue(0)->maxValue(100000)->default(0)->visible(fn (Get $get): bool => $get('cost_model') === 'per_seat'),
                TextInput::make('note')->label(__('Reason / note'))->maxLength(255),
            ])->action(function (Contract $record, array $data): void {
                Gate::authorize('update', $record);
                if ($record->automatic_expenses) {
                    Gate::authorize('create', BudgetExpense::class);
                }
                DB::transaction(function () use ($record, $data): void {
                    $record = Contract::lockForUpdate()->findOrFail($record->id);
                    if ($record->charges()->where('period_start', '>=', $data['effective_on'])->whereHas('expense', fn ($query) => $query->where('status', 'confirmed'))->exists()) {
                        throw ValidationException::withMessages(['effective_on' => __('Expenses for this period have already been confirmed. Please choose a later date.')]);
                    }
                    ContractRate::create(['contract_id' => $record->id, 'effective_on' => $data['effective_on'], 'cost_model' => $data['cost_model'],
                        'base_cents' => Eur::parse($data['base_eur']), 'unit_cents' => Eur::parse($data['unit_eur'] ?? '0'),
                        'quantity' => $data['quantity'] ?? 0, 'note' => $data['note'] ?? null]);
                    if ($record->automatic_expenses) {
                        self::synchronize($record);
                    }
                });
                Notification::make()->title(__('Price version created'))->success()->send();
            });
    }
}
