<?php

namespace App\Filament\Imports;

use App\Eur;
use App\Models\Contract;
use Filament\Actions\Imports\ImportColumn;
use Illuminate\Support\Facades\Gate;

class ContractImporter extends OperationsImporter
{
    protected static ?string $model = Contract::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('contract_number')->label(__('Contract number'))->guess(['Vertragskennzeichen'])->requiredMapping()->rules(['required', 'string', 'max:120'])->castStateUsing(fn ($state) => trim((string) $state)),
            ImportColumn::make('name')->label(__('Designation'))->guess(['Bezeichnung'])->requiredMapping()->rules(['required', 'string', 'max:255']),
            ImportColumn::make('provider')->label(__('Provider'))->guess(['Anbieter'])->requiredMapping()->rules(['required', 'string', 'max:255']),
            ImportColumn::make('starts_on')->label(__('Start'))->guess(['Beginn'])->requiredMapping()->rules(['required', 'date_format:Y-m-d'])->example('2026-01-01'),
            ImportColumn::make('minimum_term_ends_on')->label(__('Minimum term until'))->guess(['Mindestlaufzeit bis', 'Mindestlaufzeit'])->rules(['nullable', 'date_format:Y-m-d']),
            ImportColumn::make('ends_on')->label(__('End'))->guess(['Ende'])->rules(['nullable', 'date_format:Y-m-d']),
            ImportColumn::make('type')->label(__('Contract type'))->guess(['Vertragsart'])->ignoreBlankState()->castStateUsing(fn ($state) => self::option($state, Contract::TYPES)),
            ImportColumn::make('status')->label(__('Status'))->ignoreBlankState()->castStateUsing(fn ($state) => self::option($state, Contract::STATUSES)),
            ImportColumn::make('notice_months')->label(__('Notice period months'))->guess(['Kündigungsfrist Monate'])->ignoreBlankState()->rules(['nullable', 'integer', 'min:0', 'max:60']),
            ImportColumn::make('renewal_months')->label(__('Renewal months'))->guess(['Verlängerung Monate'])->ignoreBlankState()->rules(['nullable', 'integer', 'min:0', 'max:120']),
            ImportColumn::make('billing_interval')->label(__('Billing interval'))->guess(['Zahlungsintervall'])->ignoreBlankState()->castStateUsing(fn ($state) => self::option($state, Contract::INTERVALS)),
            ImportColumn::make('amount_eur')->label(__('Cost per interval EUR'))->guess(['Kosten pro Intervall EUR'])->ignoreBlankState()->rules(['nullable', 'regex:'.Eur::INPUT_PATTERN])->example('29.99'),
            ImportColumn::make('note')->label(__('Note'))->guess(['Notiz']),
        ];
    }

    public function resolveRecord(): Contract
    {
        Gate::forUser($this->import->user)->authorize('import', Contract::class);

        return Contract::query()->where('contract_number', $this->data['contract_number'])->first() ?? new Contract;
    }

    protected static function option(mixed $value, array $options): string
    {
        $value = mb_strtolower(trim((string) $value));
        foreach ($options as $key => $label) {
            if ($value === mb_strtolower($label) || $value === mb_strtolower(__($label, [], 'de')) || $value === $key) {
                return $key;
            }
        }

        return $value;
    }
}
