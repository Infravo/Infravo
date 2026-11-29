<?php

namespace App\Filament;

use App\DocumentAccess;
use App\InvoiceRouting;
use App\Models\Department;
use App\Models\InvoiceInboxItem;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;

class InvoiceReviewForm
{
    /** @return list<Component> */
    public static function schema(InvoiceInboxItem $item): array
    {
        return [
            Section::make(__('Invoice details'))->compact()->columns(2)->schema([
                TextInput::make('supplier_name')->label(__('Invoicing party'))->required()->maxLength(255),
                TextInput::make('reference')->label(__('Invoice number'))->required()->maxLength(120),
                OperationsForms::money('net_eur', __('Net'))->live(onBlur: true)->visible(fn (Get $get): bool => $get('source_currency') === 'EUR'),
                OperationsForms::money('gross_eur', __('Gross'))->visible(fn (Get $get): bool => $get('source_currency') === 'EUR'),
                OperationsForms::money('source_net_eur', __('Net (original currency)'))->currency(fn (Get $get): string => $get('source_currency') ?? 'EUR')->live(onBlur: true)
                    ->visible(fn (Get $get): bool => $get('source_currency') !== 'EUR'),
                OperationsForms::money('source_gross_eur', __('Gross (original currency)'))->currency(fn (Get $get): string => $get('source_currency') ?? 'EUR')
                    ->visible(fn (Get $get): bool => $get('source_currency') !== 'EUR'),
                OperationsForms::date('issued_on')->label(__('Invoice date'))->required(),
                OperationsForms::date('payment_due_on')->label(__('Payment due date'))->required()->afterOrEqual('issued_on'),

            ]),
            Section::make(__('Approval'))->compact()->columns(['default' => 1, 'md' => 3])->schema([
                Select::make('approval_target')->label(__('Approval by'))->options(['person' => __('Person'), 'department' => __('Department')])
                    ->default('person')->required()->live()->afterStateUpdated(function (Set $set): void {
                        $set('approver_id', null);
                        $set('department_id', null);
                    }),
                OperationsForms::users('approver_id', __('Approver'))->required()
                    ->options(fn (Get $get): array => OperationsForms::userOptions(DocumentAccess::approvers(self::netCents($get), [auth()->id()])))
                    ->visible(fn (Get $get): bool => $get('approval_target') === 'person')
                    ->hintAction(OperationsForms::help(__('Only other authorised people whose job title has a sufficient net limit can be selected.'))),
                Select::make('department_id')->label(__('Department'))->required()->searchable()->preload()->live()
                    ->options(fn (Get $get): array => Department::with('approver.jobTitle')->where('active', true)->orderBy('name')->get()
                        ->filter(fn (Department $department): bool => $department->approver !== null && DocumentAccess::canCover($department->approver, self::netCents($get), [auth()->id()]))
                        ->mapWithKeys(fn (Department $department): array => [$department->id => $department->name.' · '.$department->approver->name])->all())
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        $department = filled($state) ? Department::find($state) : null;
                        if ($department !== null && $department->active) {
                            $set('cost_center', $department->cost_center);
                        }
                    })
                    ->visible(fn (Get $get): bool => $get('approval_target') === 'department')
                    ->hintAction(OperationsForms::help(__('Departments and their approvers are maintained in the settings. The same permissions and net limits apply.'))),
                TextInput::make('cost_center')->label(__('Cost center'))->required()->maxLength(120),
                Checkbox::make('remember_assignment')->label(__('Remember assignment for similar invoices'))->default(true)->columnSpanFull()
                    ->hintAction(OperationsForms::help(__('Recognises :supplier by the confirmed supplier, the currency and the service type ":context". You can pass on individual cases without learning. Approval is still given by a person.', ['supplier' => $item->suggested_data['supplier_name'] ?? __('the supplier'), 'context' => __(InvoiceRouting::CONTEXTS[InvoiceRouting::context($item)])]))),
            ]),
            Section::make(__('Further details'))->compact()->collapsed(fn (Get $get): bool => ($get('source_currency') ?? 'EUR') === 'EUR')->collapsible()->columns(2)->schema([
                Select::make('source_currency')->label(__('Currency'))->default('EUR')->required()->live()
                    ->options(array_combine(['EUR', 'USD', 'GBP', 'CHF', 'CAD', 'AUD', 'JPY', 'SEK', 'NOK', 'DKK', 'PLN'], ['EUR', 'USD', 'GBP', 'CHF', 'CAD', 'AUD', 'JPY', 'SEK', 'NOK', 'DKK', 'PLN']))
                    ->afterStateUpdated(function (Set $set): void {
                        foreach (['net_eur', 'gross_eur', 'source_net_eur', 'source_gross_eur'] as $field) {
                            $set($field, null);
                        }
                    }),
                TextInput::make('exchange_rate')->label(__('Rate: 1 unit of original currency in EUR'))->live(onBlur: true)
                    ->required()->visible(fn (Get $get): bool => $get('source_currency') !== 'EUR')
                    ->hintAction(OperationsForms::help(__('Check the exchange rate. Approval limits apply to the converted net amount in EUR.'))),
                Select::make('type')->label(__('Receipt type'))->options(['invoice' => __('Invoice'), 'credit_note' => __('Credit note')])->required()->default('invoice'),
                OperationsForms::date('service_on')->label(__('Service date (optional)')),
                Textarea::make('note')->label(__('Review note (optional)'))->maxLength(5000)->columnSpanFull(),
            ]),
        ];
    }

    public static function netCents(Get $get): int
    {
        try {
            if (($get('source_currency') ?? 'EUR') === 'EUR') {
                return OperationsForms::moneyCents($get('net_eur')) ?? PHP_INT_MAX;
            }
            $amount = OperationsForms::moneyCents($get('source_net_eur'));
            $rate = (string) $get('exchange_rate');
            if ($amount === null || preg_match('/\A\d{1,7}(?:\.\d{1,8})?\z/', $rate) !== 1 || bccomp($rate, '0', 8) <= 0) {
                return PHP_INT_MAX;
            }

            return (int) bcadd(bcmul((string) $amount, $rate, 8), '0.5', 0);
        } catch (ValidationException) {
            return PHP_INT_MAX;
        }
    }
}
