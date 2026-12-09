<?php

namespace App\Filament\Resources\Contracts;

use App\DomainAccess;
use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\Contracts\Pages\CreateContract;
use App\Filament\Resources\Contracts\Pages\EditContract;
use App\Filament\Resources\Contracts\Pages\ListContracts;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Filament\Resources\Contracts\RelationManagers\TasksRelationManager;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\LocalDate;
use App\Locales;
use App\Models\Asset;
use App\Models\BudgetExpense;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\ContractRate;
use App\Models\Supplier;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class ContractResource extends Resource
{
    protected static ?string $model = Contract::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'contract_number', 'provider'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([__('Contract number') => $record->contract_number, __('Provider') => $record->provider]);
    }

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('Contract/License');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Contracts & licenses');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Contract'))->schema([
                TextInput::make('contract_number')->label(__('Contract reference'))->required()->maxLength(120)->unique(ignoreRecord: true)->helperText(__('Unique contract number or internal reference.')),
                OperationsForms::supplier('provider'),
                TextInput::make('name')->label(__('Label'))->required()->maxLength(255),
                TextInput::make('provider')->label(__('Provider'))->required()->maxLength(255),
            ]),
            FormLayout::section(__('Term and cancellation'))->schema([
                OperationsForms::date('starts_on')->label(__('Start'))->required(),
                OperationsForms::date('minimum_term_ends_on')->label(__('Minimum term until'))->afterOrEqual('starts_on')
                    ->helperText(__('Optional. For contracts that run on until cancelled after a minimum term, e.g. mobile contracts.')),
                OperationsForms::date('ends_on')->label(__('End'))->afterOrEqual('starts_on'),
                TextInput::make('notice_months')->label(__('Notice period in months'))->integer()->minValue(0)->maxValue(60)->default(0)->required(),
                TextInput::make('renewal_months')->label(__('Renewal in months'))->integer()->minValue(0)->maxValue(120)->default(0)->required(),
            ])->description(__('Without an end date the contract is open-ended. The contract end is updated manually.')),
            FormLayout::section(__('Billing and budget'))->description(__('Expected expenses are created when due. Only the confirmation counts as an actual expense. A budget line must be assigned for each service year.'))->schema([
                Toggle::make('automatic_expenses')->label(__('Create expected contract expenses automatically'))->default(false)->live()->columnSpanFull(),
                OperationsForms::date('billing_anchor_on')->label(__('First service period to record, from'))->afterOrEqual('starts_on')->required(fn (Get $get): bool => (bool) $get('automatic_expenses')),
                Select::make('payment_timing')->label(__('Billing'))->options(['advance' => __('In advance'), 'arrears' => __('After the service period ends')])->default('advance')->required(),
                TextInput::make('payment_offset_days')->label(__('Payment due after billing'))->suffix(__('days'))->integer()->minValue(0)->maxValue(365)->default(0)->required(),
            ])->columns(['default' => 1, 'lg' => 3])->columnSpanFull(),
            FormLayout::section(__('Notes'))->schema([
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ]),
        ], aside: [
            FormLayout::section(__('Classification'))->schema([
                Select::make('type')->label(__('Contract type'))->options(Locales::labels(Contract::TYPES))->default('subscription')->required(),
                Select::make('status')->label(__('Status'))->options(Locales::labels(Contract::STATUSES))->default('active')->required(),
                OperationsForms::related('asset_id', __('Assigned device'), 'asset', Asset::class),
            ])->columns(1),
            FormLayout::section(__('Costs'))->schema([
                Select::make('billing_interval')->label(__('Payment interval'))->options(Locales::labels(Contract::INTERVALS))->default('monthly')->required(),
                OperationsForms::money('amount_eur', __('Cost per interval'))->default('0.00'),
            ])->columns(1),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, stats: [
            DetailLayout::stat(TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(Contract::STATUSES[$state]))->badge()
                ->belowContent(fn (Contract $record): string => __(Contract::TYPES[$record->type]))),
            DetailLayout::stat(TextEntry::make('amount_cents')->label(__('Cost per interval'))->icon('heroicon-o-banknotes')->formatStateUsing(fn ($state, Contract $record) => Eur::format($record->expectedAmountOn(LocalDate::today()->toDateString())))
                ->belowContent(fn (Contract $record): string => __(Contract::INTERVALS[$record->billing_interval]))),
            DetailLayout::stat(TextEntry::make('notice_due_on')->label(__('Notice deadline'))->icon('heroicon-o-calendar')->date()->placeholder(__('No fixed end'))
                ->belowContent(fn (Contract $record): string => match (true) {
                    filled($record->ends_on) => __('Ends :date', ['date' => Locales::date(Carbon::parse($record->ends_on))]),
                    filled($record->minimum_term_ends_on) => __('Open-ended, minimum term until :date', ['date' => Locales::date(Carbon::parse($record->minimum_term_ends_on))]),
                    default => __('Open-ended'),
                })),
            DetailLayout::stat(TextEntry::make('year_plan')->label(fn (): string => __('Payment schedule :year', ['year' => LocalDate::year()]))->icon('heroicon-o-chart-bar')
                ->state(fn (Contract $record) => Eur::format($record->plannedCostForYear(LocalDate::year())))
                ->belowContent(__('Forecast, not actual payments'))),
        ], main: [
            Section::make(__('Payment schedule'))->description(__('Amounts per service period. Price levels and automatic expenses use the same periods.'))->schema([
                RepeatableEntry::make('charges')->hiddenLabel()->table([
                    TableColumn::make(__('From')), TableColumn::make(__('Until')), TableColumn::make(__('Due')), TableColumn::make(__('Expected')), TableColumn::make(__('Status')),
                ])->schema([
                    TextEntry::make('period_start')->date(), TextEntry::make('period_end')->date(), TextEntry::make('due_on')->date(),
                    TextEntry::make('expected_cents')->formatStateUsing(fn ($state) => Eur::format((int) $state)),
                    TextEntry::make('expense.status')->state(fn (ContractCharge $record): string => $record->status === 'cancelled' ? __('Cancelled') : __(BudgetExpense::STATUSES[$record->expense?->status] ?? 'Planned'))->badge(),
                ])->placeholder(__('No payment schedule yet. Enable the automation and assign a budget line.')),
            ])->visible(fn (): bool => DomainAccess::canRead(BudgetExpense::class)),
            Section::make(__('Price and license history'))->schema([
                RepeatableEntry::make('rates')->hiddenLabel()->table([
                    TableColumn::make(__('Valid from')), TableColumn::make(__('Cost model')), TableColumn::make(__('Licenses')), TableColumn::make(__('Amount / interval')),
                ])->schema([
                    TextEntry::make('effective_on')->date(),
                    TextEntry::make('cost_model')->formatStateUsing(fn ($state): string => __(ContractRate::COST_MODELS[$state])),
                    TextEntry::make('quantity'), TextEntry::make('total')->state(fn (ContractRate $record): string => Eur::format($record->totalCents())),
                ])->placeholder(__('The base amount of the contract applies.')),
            ]),
            Section::make(__('Term and cancellation'))->icon('heroicon-o-clock')->schema([
                TextEntry::make('starts_on')->label(__('Start'))->date(),
                TextEntry::make('minimum_term_ends_on')->label(__('Minimum term until'))->date()->placeholder('—'),
                TextEntry::make('ends_on')->label(__('End'))->date()->placeholder(__('Open-ended')),
                TextEntry::make('notice_months')->label(__('Notice period (months)')),
                TextEntry::make('notice_due_on')->label(__('Notice deadline'))->date()->placeholder(__('No fixed end')),
                TextEntry::make('renewal_months')->label(__('Renewal (months)')),
            ])->columns(['default' => 1, 'sm' => 2, 'lg' => 3]),
            Section::make(__('Documents'))->icon('heroicon-o-paper-clip')->schema([
                OperationsAttachmentActions::entry(),
            ]),
            Section::make(__('Notes'))->icon('heroicon-o-pencil-square')->schema([
                TextEntry::make('note')->label(__('Note'))->hiddenLabel()->placeholder('—'),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Master data'), 'heroicon-o-document-text', [
                TextEntry::make('contract_number')->label(__('Contract reference'))->copyable(),
                TextEntry::make('name')->label(__('Label')),
                TextEntry::make('supplier.name')->label(__('Supplier'))->placeholder('—')
                    ->visible(fn (): bool => DomainAccess::canRead(Supplier::class))
                    ->url(fn ($record): ?string => $record->supplier !== null && Gate::allows('view', $record->supplier)
                        ? SupplierResource::getUrl('view', ['record' => $record->supplier]) : null),
                TextEntry::make('provider')->label(__('Provider')),
                TextEntry::make('type')->label(__('Contract type'))->formatStateUsing(fn ($state): string => __(Contract::TYPES[$state])),
                TextEntry::make('asset.name')->label(__('Device'))->placeholder('—')->visible(fn () => DomainAccess::canRead(Asset::class))
                    ->url(fn (Contract $record) => $record->asset ? AssetResource::getUrl('view', ['record' => $record->asset]) : null),
            ]),
            DetailLayout::keyValues(__('Costs and payment'), 'heroicon-o-banknotes', [
                TextEntry::make('amount_cents')->label(__('Cost per interval'))->formatStateUsing(fn ($state, Contract $record) => Eur::format($record->expectedAmountOn(LocalDate::today()->toDateString()))),
                TextEntry::make('billing_interval')->label(__('Payment interval'))->formatStateUsing(fn ($state): string => __(Contract::INTERVALS[$state])),
            ]),
            DetailLayout::keyValues(__('Procurement'), 'heroicon-o-shopping-cart', [
                TextEntry::make('procurementItem.request.number')->label(__('Procurement request'))
                    ->url(fn (Contract $record): ?string => $record->procurementItem === null ? null : ProcurementRequestResource::getUrl('view', ['record' => $record->procurementItem->request])),
            ])->visible(fn (Contract $record): bool => $record->procurementItem !== null && Gate::allows('view', $record->procurementItem->request)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('contract_number')->label(__('Code'))->searchable()->sortable(), TextColumn::make('name')->label(__('Contract'))->searchable()->sortable(),
            TextColumn::make('provider')->label(__('Provider'))->searchable()->sortable(), TextColumn::make('type')->label(__('Type'))->formatStateUsing(fn ($state): string => __(Contract::TYPES[$state])),
            TextColumn::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(Contract::STATUSES[$state]))->badge(),
            TextColumn::make('amount_cents')->label(__('Costs'))->alignEnd()->formatStateUsing(fn ($state, Contract $record) => Eur::format($record->expectedAmountOn(LocalDate::today()->toDateString()))),
            TextColumn::make('billing_interval')->label(__('Interval'))->formatStateUsing(fn ($state): string => __(Contract::INTERVALS[$state] ?? $state))->sortable(),
            TextColumn::make('minimum_term_ends_on')->label(__('Minimum term until'))->date()->placeholder('—')->sortable()->toggleable(),
            TextColumn::make('ends_on')->label(__('End'))->date()->placeholder(__('Open-ended'))->sortable(),
            TextColumn::make('notice_due_on')->label(__('Cancel by'))->date()->sortable(),
        ])->filters([
            SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(Contract::STATUSES)), SelectFilter::make('type')->label(__('Contract type'))->options(Locales::labels(Contract::TYPES)),
            Filter::make('notice_soon')->label(__('Notice period within 90 days'))->query(fn (Builder $query) => $query->where('status', 'active')->whereBetween('notice_due_on', [LocalDate::today()->toDateString(), LocalDate::today()->addDays(90)->toDateString()])),
            Filter::make('end_soon')->label(__('Term ends within 90 days'))->query(fn (Builder $query) => $query->whereBetween('ends_on', [LocalDate::today()->toDateString(), LocalDate::today()->addDays(90)->toDateString()])),
        ])
            ->recordActions([
                ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                    ->label(__('Actions'))->button()->color('gray'),
            ])
            ->emptyStateHeading(__('No contracts yet'))->emptyStateDescription(__('Create a first entry.'));
    }

    public static function getRelations(): array
    {
        return [
            TasksRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListContracts::route('/'), 'create' => CreateContract::route('/create'), 'view' => ViewContract::route('/{record}'), 'edit' => EditContract::route('/{record}/edit')];
    }
}
