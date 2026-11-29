<?php

namespace App\Filament\Imports;

use App\Eur;
use App\Models\Budget;
use App\Models\BudgetLine;
use Filament\Actions\Imports\ImportColumn;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Gate;

class BudgetLineImporter extends OperationsImporter
{
    protected static ?string $model = BudgetLine::class;

    public static function getColumns(): array
    {
        return [ImportColumn::make('code')->label(__('Line code'))->guess(['Positionskennzeichen'])->requiredMapping()->rules(['required', 'string', 'max:80'])->castStateUsing(fn ($state) => trim((string) $state)),
            ImportColumn::make('name')->label(__('Designation'))->guess(['Bezeichnung'])->requiredMapping()->rules(['required', 'string', 'max:255']),
            ImportColumn::make('category')->label(__('Cost category'))->guess(['Kostenkategorie'])->ignoreBlankState()->castStateUsing(function ($state): string {
                $state = mb_strtolower(trim((string) $state));
                foreach (BudgetLine::CATEGORIES as $key => $label) {
                    if ($state === mb_strtolower($label) || $state === mb_strtolower(__($label, [], 'de')) || $state === $key) {
                        return $key;
                    }
                }

                return $state;
            }),
            ImportColumn::make('planned_eur')->label(__('Planned amount EUR'))->guess(['Planbetrag EUR'])->requiredMapping()->rules(['required', 'regex:'.Eur::INPUT_PATTERN])->example('1200.00'),
            ImportColumn::make('note')->label(__('Note'))->guess(['Notiz'])];
    }

    public static function getOptionsFormComponents(): array
    {
        return [Select::make('budget_id')->label(__('Annual budget'))->options(fn () => Budget::query()->orderByDesc('year')->pluck('year', 'id')->all())->required()];
    }

    public function resolveRecord(): BudgetLine
    {
        $gate = Gate::forUser($this->import->user);
        $gate->authorize('import', BudgetLine::class);
        $budget = Budget::query()->lockForUpdate()->findOrFail($this->options['budget_id'] ?? null);
        $gate->authorize('view', $budget);

        return BudgetLine::query()->where('budget_id', $budget->id)->where('code', $this->data['code'])->first()
            ?? new BudgetLine(['budget_id' => $budget->id]);
    }

    protected function beforeSave(): void
    {
        $this->record->budget_id = $this->options['budget_id'];
        parent::beforeSave();
    }
}
