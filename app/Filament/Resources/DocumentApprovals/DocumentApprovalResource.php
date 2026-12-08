<?php

namespace App\Filament\Resources\DocumentApprovals;

use App\DocumentAccess;
use App\DomainAccess;
use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\Resources\DocumentApprovals\Pages\CreateDocumentApproval;
use App\Filament\Resources\DocumentApprovals\Pages\EditDocumentApproval;
use App\Filament\Resources\DocumentApprovals\Pages\ListDocumentApprovals;
use App\Filament\Resources\DocumentApprovals\Pages\ViewDocumentApproval;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\LocalDate;
use App\Locales;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\Department;
use App\Models\DocumentApproval;
use App\Models\ExternalServiceProvider;
use App\Models\ProcurementRequest;
use App\Models\Supplier;
use App\ProcurementAccess;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class DocumentApprovalResource extends Resource
{
    protected static ?string $model = DocumentApproval::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('Document approval');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Document approvals');
    }

    public static function getEloquentQuery(): Builder
    {
        return auth()->user() === null ? parent::getEloquentQuery()->whereRaw('1 = 0') : DocumentAccess::query(parent::getEloquentQuery(), auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            Hidden::make('expected_revision')->default(fn (?DocumentApproval $record): int => $record?->revision ?? 1),
            View::make('filament.components.invoice-review-source')->visible(fn ($livewire): bool => $livewire instanceof CreateDocumentApproval && $livewire->inboxItemId !== null)->columnSpanFull(),
            FormLayout::section(__('Document and original'))->icon('heroicon-o-document-text')->schema([
                Select::make('type')->label(__('Document type'))->options(Locales::labels(DocumentApproval::TYPES))->default('offer')->required()->live(),
                TextInput::make('title')->label(__('Label'))->required()->maxLength(255),
                OperationsForms::supplier('supplier_name')->hintAction(OperationsForms::help(__('Optionally take it from the supplier master data. The name on the document is stored separately.'))),
                TextInput::make('supplier_name')->label(__('Provider / invoicing party'))->required()->maxLength(255),
                TextInput::make('reference')->label(__('Quote / invoice number'))->required()->maxLength(120),
                FileUpload::make('original_file')->label(fn (?DocumentApproval $record): string => $record === null ? __('Original file') : __('New original version (optional)'))
                    ->storeFiles(false)->visible(fn ($livewire): bool => ! ($livewire instanceof CreateDocumentApproval && $livewire->inboxItemId !== null))
                    ->required(fn (?DocumentApproval $record, $livewire): bool => $record === null && ! ($livewire instanceof CreateDocumentApproval && $livewire->inboxItemId !== null))
                    ->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg', 'application/xml', 'text/xml', 'text/plain'])
                    ->maxSize(10240)->columnSpanFull()
                    ->helperText(__('PDF, PNG, JPEG or XML up to 10 MB. A new original restarts the review; previous versions are kept.')),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Amounts'))->schema([
                Select::make('source_currency')->label(__('Original currency'))->options(array_combine(['EUR', 'USD', 'GBP', 'CHF', 'CAD', 'AUD', 'JPY', 'SEK', 'NOK', 'DKK', 'PLN'], ['EUR', 'USD', 'GBP', 'CHF', 'CAD', 'AUD', 'JPY', 'SEK', 'NOK', 'DKK', 'PLN']))->default('EUR')->required()->live()
                    ->afterStateUpdated(function (Set $set): void {
                        $set('source_net_eur', null);
                        $set('source_gross_eur', null);
                    }),
                OperationsForms::money('source_net_eur', __('Original net amount'))->currency(fn (Get $get): string => $get('source_currency') ?? 'EUR')->visible(fn (Get $get): bool => $get('source_currency') !== 'EUR'),
                OperationsForms::money('source_gross_eur', __('Original gross amount'))->currency(fn (Get $get): string => $get('source_currency') ?? 'EUR')->visible(fn (Get $get): bool => $get('source_currency') !== 'EUR'),
                TextInput::make('exchange_rate')->label(__('Exchange rate: 1 unit of the original currency in EUR'))->required(fn (Get $get): bool => $get('source_currency') !== 'EUR')->visible(fn (Get $get): bool => $get('source_currency') !== 'EUR')->helperText(__('EUR amounts are calculated with this manually checked rate when saving.')),
                OperationsForms::money('net_eur', __('Net amount (EUR)'))->required(fn (Get $get): bool => $get('source_currency') === 'EUR')->visible(fn (Get $get): bool => $get('source_currency') === 'EUR')->live(onBlur: true),
                OperationsForms::money('gross_eur', __('Gross amount (EUR)'))->required(fn (Get $get): bool => $get('source_currency') === 'EUR')->visible(fn (Get $get): bool => $get('source_currency') === 'EUR'),
                TextInput::make('cost_center')->label(__('Cost center'))->required()->maxLength(120),
            ]),
            FormLayout::section(__('Budget booking'))->icon('heroicon-o-chart-pie')->collapsible()->visible(fn (Get $get): bool => $get('type') !== 'offer')->schema([
                OperationsForms::date('service_on')->label(__('Service date'))->hintAction(OperationsForms::help(__('Determines the budget year; for contract periods it must be within the period.'))),
                Repeater::make('budget_allocations')->label(__('Budget allocations'))->defaultItems(0)->addActionLabel(__('Assign budget line'))->reorderable(false)->schema([
                    Select::make('budget_line_id')->label(__('Budget line'))->searchable()->preload()->required()->live()
                        ->options(fn (): array => BudgetLine::with('budget')->orderByDesc('budget_id')->get()->filter(fn (BudgetLine $line): bool => Gate::allows('view', $line))
                            ->mapWithKeys(fn (BudgetLine $line): array => [$line->id => $line->budget->year.' · '.$line->name])->all()),
                    Select::make('contract_charge_id')->label(__('Contract period (optional)'))->searchable()->preload()
                        ->options(fn (Get $get): array => ContractCharge::where('budget_line_id', $get('budget_line_id'))->where('status', 'scheduled')->orderBy('period_start')->get()
                            ->mapWithKeys(fn (ContractCharge $charge): array => [$charge->id => Locales::date(Carbon::parse($charge->period_start)).' – '.Locales::date(Carbon::parse($charge->period_end)).' · '.Eur::format($charge->expected_cents)])->all())
                        ->helperText(__('Replaces the expected amount of this period; leave empty for credit notes.')),
                    OperationsForms::money('amount_eur', __('Allocation (EUR)')),
                ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            ])->description(__('Optionally split the amount. Set the net/gross basis in the budget. After approval and handover, the invoice amount replaces the estimate. Without an allocation, nothing is booked to the budget.'))->columnSpanFull(),
        ], aside: [
            FormLayout::section(__('Deadlines'))->schema([
                OperationsForms::date('issued_on')->label(__('Document date'))->required()->default(fn (): string => LocalDate::today()->toDateString()),
                OperationsForms::date('valid_until')->label(__('Quote valid until'))->visible(fn (Get $get): bool => $get('type') === 'offer')
                    ->required(fn (Get $get): bool => $get('type') === 'offer')->default(fn (): string => LocalDate::today()->addDays(config('documents.offer_validity_days'))->toDateString())
                    ->helperText(__('14 days is a suggestion. Please confirm the validity of the original quote.')),
                OperationsForms::date('payment_due_on')->label(__('Payment due date'))->visible(fn (Get $get): bool => $get('type') !== 'offer')->required(fn (Get $get): bool => $get('type') !== 'offer'),
                OperationsForms::date('discount_due_on')->label(__('Discount deadline'))->visible(fn (Get $get): bool => $get('type') !== 'offer'),
                OperationsForms::date('review_due_on')->label(__('Internal review deadline'))->hintAction(OperationsForms::help(__('Leave empty: two calendar days before the relevant document deadline.'))),
            ])->columns(1),
            FormLayout::section(__('Approval and assignment'))->icon('heroicon-o-user-circle')->schema([
                Select::make('department_id')->label(__('Department'))->searchable()->preload()->live()
                    ->options(fn (): array => Department::where('active', true)->orderBy('name')->pluck('name', 'id')->all())
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        $department = filled($state) ? Department::find($state) : null;
                        if ($department !== null && $department->active) {
                            $set('approver_id', $department->approver_id);
                            $set('cost_center', $department->cost_center);
                        }
                    }),
                OperationsForms::users('approver_id', __('Approver'))
                    ->options(function (Get $get, ?DocumentApproval $record): array {
                        try {
                            $net = OperationsForms::moneyCents($get('net_eur'), 'net_eur') ?? 1;
                        } catch (ValidationException) {
                            $net = 1;
                        }

                        return OperationsForms::userOptions(DocumentAccess::approvers($net, [$record?->created_by_id ?? auth()->id(), $record?->reviewer_id]), $record?->approver_id);
                    })->hintAction(OperationsForms::help(__('Only other authorized people with a sufficient job title net limit.'))),
                Select::make('procurement_request_id')->label(__('Procurement request'))->searchable()->preload()
                    ->options(fn (): array => ProcurementAccess::canReadAll(auth()->user()) ? ProcurementRequest::orderByDesc('id')->limit(200)->pluck('title', 'id')->all() : [])
                    ->getSearchResultsUsing(fn (string $search): array => ProcurementAccess::canReadAll(auth()->user())
                        ? ProcurementRequest::where(fn (Builder $query): Builder => $query->where('title', 'like', '%'.$search.'%')->orWhere('number', 'like', '%'.$search.'%'))->orderByDesc('id')->limit(50)->pluck('title', 'id')->all() : [])
                    ->getOptionLabelUsing(function ($value): ?string {
                        $request = ProcurementRequest::find($value);

                        return $request !== null && Gate::allows('view', $request) ? $request->title : null;
                    })
                    ->visible(fn (): bool => ProcurementAccess::canReadAll(auth()->user()))
                    ->helperText(__('The document approval supplements the procurement request. Its order approvals are still required.')),
                OperationsForms::related('contract_id', __('Contract'), 'contract', Contract::class)->saveRelationshipsUsing(null),
                OperationsForms::related('external_service_provider_id', __('Service provider'), 'provider', ExternalServiceProvider::class)->saveRelationshipsUsing(null),
            ])->columns(1)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Original and versions'))->icon('heroicon-o-document-text')->schema([
                ViewEntry::make('original_preview')->hiddenLabel()->view('filament.components.document-original'),
                OperationsAttachmentActions::entry()->label(__('Original versions')),
            ]),
            Section::make(__('Review and decisions'))->icon('heroicon-o-check-badge')->schema([
                ViewEntry::make('decisions')->hiddenLabel()->view('filament.components.document-decisions'),
            ]),
            Section::make(__('Comments'))->icon('heroicon-o-chat-bubble-left-right')->schema([
                ViewEntry::make('discussion')->hiddenLabel()->view('filament.components.document-comments'),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Case'), 'heroicon-o-document-check', [
                TextEntry::make('number')->label(__('Case number'))->copyable(),
                TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn (string $state): string => __(DocumentApproval::STATUSES[$state]))->badge(),
                TextEntry::make('type')->label(__('Type'))->formatStateUsing(fn (string $state): string => __(DocumentApproval::TYPES[$state])),
                TextEntry::make('supplier.name')->label(__('Supplier'))->placeholder('—')
                    ->visible(fn (): bool => DomainAccess::canRead(Supplier::class))
                    ->url(fn ($record): ?string => $record->supplier !== null && Gate::allows('view', $record->supplier)
                        ? SupplierResource::getUrl('view', ['record' => $record->supplier]) : null),
                TextEntry::make('supplier_name')->label(__('Provider')),
                TextEntry::make('reference')->label(__('Document number')),
                TextEntry::make('cost_center')->label(__('Cost center')),
                TextEntry::make('net_cents')->label(__('Net'))->formatStateUsing(fn (int $state): string => Eur::format($state)),
                TextEntry::make('gross_cents')->label(__('Gross'))->formatStateUsing(fn (int $state): string => Eur::format($state)),
                TextEntry::make('source_currency')->label(__('Original currency')),
                TextEntry::make('exchange_rate')->label(__('EUR rate'))->placeholder('—'),
                TextEntry::make('service_on')->label(__('Service date'))->date()->placeholder('—'),
                ViewEntry::make('budget_assignments')->hiddenLabel()->view('filament.components.invoice-budget-assignments'),
            ]),
            DetailLayout::keyValues(__('Deadlines and responsibility'), 'heroicon-o-clock', [
                TextEntry::make('valid_until')->label(__('Quote valid until'))->date()->visible(fn (DocumentApproval $record): bool => $record->type === 'offer'),
                TextEntry::make('payment_due_on')->label(__('Payment due date'))->date()->visible(fn (DocumentApproval $record): bool => $record->type !== 'offer'),
                TextEntry::make('discount_due_on')->label(__('Discount deadline'))->date()->placeholder('—')->visible(fn (DocumentApproval $record): bool => $record->type !== 'offer'),
                TextEntry::make('review_due_on')->label(__('Internal review deadline'))->date(),
                TextEntry::make('approver.name')->label(__('Approver'))->placeholder(__('Not assigned yet')),
                TextEntry::make('department.name')->label(__('Department'))->placeholder('—'),
                TextEntry::make('reviewer_name')->label(__('IT-reviewed by'))->placeholder(__('Pending')),
                TextEntry::make('reviewed_at')->label(__('IT-reviewed on'))->dateTime(null, config('documents.timezone'))->placeholder(__('Pending')),
                TextEntry::make('it_note')->label(__('IT review note'))->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Assignment and handover'), 'heroicon-o-arrow-top-right-on-square', [
                TextEntry::make('procurementRequest.number')->label(__('Procurement request'))->placeholder('—')
                    ->visible(fn (DocumentApproval $record): bool => $record->procurement_request_id !== null && Gate::allows('view', $record->procurementRequest)),
                TextEntry::make('contract.name')->label(__('Contract'))->placeholder('—')
                    ->visible(fn (DocumentApproval $record): bool => $record->contract_id !== null && Gate::allows('view', $record->contract)),
                TextEntry::make('fulfillment_reference')->label(__('Order / handover reference'))->placeholder('—'),
                TextEntry::make('fulfilled_at')->label(__('Ordered / handed over on'))->dateTime(null, config('documents.timezone'))->placeholder('—'),
                TextEntry::make('completed_at')->label(__('Completed on'))->dateTime(null, config('documents.timezone'))->placeholder('—'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at', 'desc')->columns([
            TextColumn::make('number')->label(__('Case'))->searchable(),
            TextColumn::make('title')->label(__('Document'))->searchable()->description(fn (DocumentApproval $record): string => $record->supplier_name.' · '.$record->reference),
            TextColumn::make('type')->label(__('Type'))->formatStateUsing(fn (string $state): string => __(DocumentApproval::TYPES[$state])),
            TextColumn::make('net_cents')->label(__('Net'))->formatStateUsing(fn (int $state): string => Eur::format($state))->sortable(),
            TextColumn::make('status')->label(__('Status'))->formatStateUsing(fn (string $state): string => __(DocumentApproval::STATUSES[$state]))->badge()
                ->color(fn (string $state): string => match ($state) {
                    'approved', 'ordered', 'handed_over', 'completed' => 'success', 'expired', 'rejected' => 'danger', 'awaiting_approval' => 'warning', default => 'gray'
                }),
            TextColumn::make('review_due_on')->label(__('Review deadline'))->date()->sortable(),
            TextColumn::make('valid_until')->label(__('Quote expiry'))->date()->placeholder('—')->sortable(),
            TextColumn::make('approver.name')->label(__('Approver'))->placeholder('—'),
        ])->filters([
            SelectFilter::make('type')->label(__('Document type'))->options(Locales::labels(DocumentApproval::TYPES)),
            SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(DocumentApproval::STATUSES)),
            Filter::make('my_approvals')->label(__('My open approvals'))->query(fn (Builder $query): Builder => $query->where('approver_id', auth()->id())->where('status', 'awaiting_approval')),
            Filter::make('due_soon')->label(__('Deadline in the next 3 days'))->query(fn (Builder $query): Builder => $query->whereIn('status', ['draft', 'awaiting_approval'])->where('review_due_on', '<=', LocalDate::today()->addDays(3)->toDateString())),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()])->label(__('Actions'))->iconButton()])
            ->recordUrl(fn (DocumentApproval $record): string => self::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('No document approvals yet'))->emptyStateDescription(__('Record a quote or an invoice for IT review.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListDocumentApprovals::route('/'), 'create' => CreateDocumentApproval::route('/create'),
            'view' => ViewDocumentApproval::route('/{record}'), 'edit' => EditDocumentApproval::route('/{record}/edit')];
    }
}
