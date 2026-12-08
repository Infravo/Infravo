<?php

namespace App\Filament\Resources\ProcurementRequests;

use App\DocumentAccess;
use App\DomainAccess;
use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\Resources\ProcurementRequests\RelationManagers\TasksRelationManager;
use App\Locales;
use App\Models\Asset;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\Models\SupportTicket;
use App\ProcurementAccess;
use App\ProcurementApproval;
use App\ProcurementStatus;
use App\Services\Sap\ServiceLayerClient;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class ProcurementRequestResource extends Resource
{
    protected static ?string $model = ProcurementRequest::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-cart';

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getNavigationLabel(): string
    {
        return __('Procurement');
    }

    public static function getModelLabel(): string
    {
        return __('Procurement request');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Procurement requests');
    }

    public static function canViewAny(): bool
    {
        return auth()->user() !== null && ProcurementAccess::canReadAll(auth()->user());
    }

    public static function canCreate(): bool
    {
        return auth()->user() !== null && ProcurementAccess::canCreateInfravo(auth()->user());
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['requester', 'budgetLine', 'items.budgetLine.budget', 'supportTicket.approver.jobTitle', 'approver.jobTitle']);

        return auth()->user() === null ? $query->whereRaw('1 = 0') : ProcurementAccess::query($query, auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Requirement'))->schema([
                TextInput::make('title')->label(__('What is needed?'))->required()->maxLength(255)->columnSpanFull(),
                Textarea::make('justification')->label(__('Justification'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ]),
            FormLayout::section(__('Items'))->schema([
                Repeater::make('items')->label(__('Items'))->hiddenLabel()->collapsible()->itemLabel(fn (array $state): string => filled($state['description'] ?? null) ? $state['description'] : __('New item'))->defaultItems(1)->minItems(1)->maxItems(100)->addActionLabel(__('Add item'))->schema([
                    Hidden::make('id'),
                    Select::make('category')->label(__('Type'))->options(Locales::labels(ProcurementRequestItem::CATEGORIES))->required()->live(),
                    TextInput::make('description')->label(__('Designation'))->maxLength(255)->required()->columnSpan(['default' => 1, 'md' => 2]),
                    TextInput::make('quantity')->label(__('Quantity'))->default('1')->required()->inputMode('decimal')->live(onBlur: true),
                    OperationsForms::money('unit_price_eur', __('Net unit price'))->live(onBlur: true),
                    TextInput::make('unit')->label(__('Unit'))->default(__('pcs'))->maxLength(40),
                    FormLayout::section(__('Quote and budget'))->schema([
                        OperationsForms::supplier('vendor_name'),
                        TextInput::make('vendor_name')->label(__('Vendor'))->maxLength(255),
                        TextInput::make('offer_reference')->label(__('Quote number'))->maxLength(255),
                        TextInput::make('product_url')->label(__('Product link'))->url()->maxLength(2000),
                        Select::make('budget_line_id')->label(__('Budget line in the annual budget (optional)'))
                            ->options(fn (): array => static::budgetLineOptions())->searchable()->preload()
                            ->visible(fn (): bool => DomainAccess::canRead(BudgetLine::class))
                            ->dehydrated(fn (): bool => DomainAccess::canRead(BudgetLine::class))->validatedWhenNotDehydrated(false)
                            ->hintAction(OperationsForms::help(__('Optional link to the annual plan. The options show the year, code and name of the budget line.')))
                            ->columnSpanFull(),
                        TextInput::make('term_months')->label(__('Term (months)'))->integer()->minValue(1)->maxValue(120)->visible(fn (Get $get): bool => in_array($get('category'), ['software', 'license'], true)),
                    ])->collapsed()->columns(['default' => 1, 'md' => 2]),
                ])->columns(['default' => 1, 'md' => 3])->columnSpanFull(),
                TextEntry::make('estimated_total')->label(__('Total net'))->state(function (Get $get): string {
                    $total = 0;
                    try {
                        foreach ($get('items') ?? [] as $item) {
                            $quantity = Eur::parse($item['quantity'] ?? '0') ?? 0;
                            $price = OperationsForms::moneyCents($item['unit_price_eur'] ?? '0') ?? 0;
                            $total += intdiv($quantity * $price + 50, 100);
                        }

                        return Eur::format($total);
                    } catch (ValidationException) {
                        return __('Please enter quantities and prices with at most two decimal places.');
                    }
                }),
            ])->columns(1),
        ], aside: [
            FormLayout::section(__('Approval and date'))->schema([
                ...static::approvalFields(),
                OperationsForms::date('required_date')->label(__('Required by')),
                Select::make('priority')->label(__('Priority'))->options(Locales::labels(SupportTicket::PRIORITIES))->default('normal')->required(),
            ])->columns(1)->description(__('Select an approver or optionally link your own hardware ticket. The net limit applies to the whole request.')),
        ]);
    }

    /** @return array<int, string> */
    public static function budgetLineOptions(): array
    {
        if (! DomainAccess::canRead(BudgetLine::class)) {
            return [];
        }

        return BudgetLine::query()->with('budget')->orderBy('code')->get()
            ->filter(fn (BudgetLine $line): bool => Gate::allows('view', $line))
            ->sortByDesc(fn (BudgetLine $line): int => $line->budget->year)
            ->mapWithKeys(fn (BudgetLine $line): array => [$line->id => static::budgetLineLabel($line)])->all();
    }

    private static function budgetLineLabel(BudgetLine $line): string
    {
        return $line->budget->year.' · '.$line->code.' · '.$line->name;
    }

    /** @return array<Select> */
    public static function approvalFields(): array
    {
        return [
            Select::make('support_ticket_id')->label(__('Hardware ticket (optional)'))
                ->options(fn (?ProcurementRequest $record): array => SupportTicket::where('requester_id', $record?->requester_id ?? auth()->id())
                    ->where('category', 'hardware')->whereNotIn('status', ['resolved', 'closed'])->orderByDesc('id')->get()
                    ->mapWithKeys(fn (SupportTicket $ticket): array => [$ticket->id => $ticket->number.' · '.$ticket->subject])->all())
                ->searchable()->live()->afterStateUpdated(function (Set $set, mixed $state): void {
                    if (filled($state)) {
                        $set('approver_id', null);
                    }
                })->hintAction(OperationsForms::help(__('The assigned manager approves the order through this ticket.'))),
            OperationsForms::users('approver_id', __('Direct approver'))
                ->options(function (Get $get, ?ProcurementRequest $record): array {
                    try {
                        $total = 0;
                        $items = $get('items');
                        foreach ($items ?? [] as $item) {
                            $total += intdiv((Eur::parse($item['quantity'] ?? '0') ?? 0) * (OperationsForms::moneyCents($item['unit_price_eur'] ?? '0') ?? 0) + 50, 100);
                        }

                        return OperationsForms::userOptions(ProcurementApproval::options($record?->requester_id ?? auth()->id(), $items === null ? ($record?->total_cents ?? 1) : max(1, $total)), $record?->approver_id);
                    } catch (ValidationException) {
                        return [];
                    }
                })->searchable()->live()->required(fn (Get $get): bool => blank($get('support_ticket_id')))
                ->afterStateUpdated(function (Set $set, mixed $state): void {
                    if (filled($state)) {
                        $set('support_ticket_id', null);
                    }
                })->hintAction(OperationsForms::help(__('Alternative to the ticket. Shows other authorised people whose job title has a sufficient net limit.'))),
        ];
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, stats: [
            DetailLayout::stat(TextEntry::make('total_cents')->label(__('Total net'))->icon('heroicon-o-document-text')
                ->formatStateUsing(fn (int $state): string => Eur::format($state))
                ->belowContent(fn (ProcurementRequest $record): string => trans_choice('{1} :count item|[2,*] :count items', $record->items->count(), ['count' => $record->items->count()]))),
            DetailLayout::stat(TextEntry::make('status')->label(__('Status'))->badge()
                ->belowContent(fn (ProcurementRequest $record): string => $record->required_date !== null ? __('Required by :date', ['date' => Locales::date($record->required_date)]) : __('No delivery date'))),
            DetailLayout::stat(TextEntry::make('order_approval')->label(__('Order approval'))->icon('heroicon-o-shield-check')
                ->state(fn (ProcurementRequest $record): string => Str::before($record->approvalLabel(), ' – '))
                ->color(fn (ProcurementRequest $record): string => match ($record->supportTicket?->approval_status ?? $record->approval_status) {
                    'approved' => 'success', 'rejected' => 'danger', default => 'warning'
                })
                ->belowContent(fn (ProcurementRequest $record): string => ($record->approver?->name ?? $record->supportTicket?->approver?->name) ?? __('No approver yet'))),
            DetailLayout::stat(TextEntry::make('delivery')->label(__('Delivery'))->icon('heroicon-o-truck')
                ->state(fn (ProcurementRequest $record): string => $record->items->filter(fn (ProcurementRequestItem $item): bool => $item->received_hundredths >= $item->quantity_hundredths)->count().' / '.$record->items->count())
                ->belowContent(__('Items fully delivered'))),
        ], main: [
            Section::make(__('Requirement'))->icon('heroicon-o-clipboard-document')->schema([
                TextEntry::make('title')->hiddenLabel()->weight(FontWeight::SemiBold),
                TextEntry::make('justification')->label(__('Justification'))->placeholder('—'),
            ]),
            Section::make(__('Items'))->icon('heroicon-o-list-bullet')->description(__('What is to be procured, with vendor and quote.'))->schema([
                RepeatableEntry::make('items')->label(__('Items'))->hiddenLabel()->table([
                    TableColumn::make(__('Designation')), TableColumn::make(__('Quantity'))->alignment(Alignment::End),
                    TableColumn::make(__('Net unit price'))->alignment(Alignment::End), TableColumn::make(__('Net total'))->alignment(Alignment::End),
                    TableColumn::make(__('Delivered'))->alignment(Alignment::End),
                ])->schema([
                    TextEntry::make('description')->html()->formatStateUsing(fn (string $state, ProcurementRequestItem $record): HtmlString => static::itemDescription($record)),
                    TextEntry::make('quantity_hundredths')->alignEnd()->formatStateUsing(fn (int $state): string => Eur::quantity($state)),
                    TextEntry::make('unit_price_cents')->alignEnd()->color('gray')->formatStateUsing(fn (int $state): string => Eur::format($state)),
                    TextEntry::make('line_total_cents')->alignEnd()->weight(FontWeight::SemiBold)->formatStateUsing(fn (int $state): string => Eur::format($state)),
                    TextEntry::make('received_hundredths')->alignEnd()->formatStateUsing(fn (int $state): string => Eur::quantity($state)),
                ])->extraAttributes(['class' => 'infravo-line-items']),
                TextEntry::make('total_cents')->label(__('Total net'))->inlineLabel()->alignEnd()->weight(FontWeight::Bold)->formatStateUsing(fn (int $state): string => Eur::format($state)),
            ]),
            Section::make(__('Document approvals'))->icon('heroicon-o-document-check')->schema([
                ViewEntry::make('document_approvals')->hiddenLabel()->view('filament.components.procurement-documents'),
            ])->visible(fn (): bool => DocumentAccess::canReview(auth()->user()) || DocumentAccess::canApprove(auth()->user()) || DocumentAccess::canAccount(auth()->user())),
            Section::make(__('Quotes and receipts'))->key('attachmentsSection')->icon('heroicon-o-paper-clip')
                ->headerActions([OperationsAttachmentActions::uploadAction()->label(__('Upload'))])
                ->schema([OperationsAttachmentActions::entry()]),
        ], aside: [
            DetailLayout::keyValues(__('Procurement request'), 'heroicon-o-identification', [
                TextEntry::make('number')->label(__('Request number'))->copyable(),
                TextEntry::make('requester.name')->label(__('Requester')),
                TextEntry::make('priority')->label(__('Priority'))->badge()->color(fn (string $state): string => match ($state) {
                    'urgent' => 'danger', 'high' => 'warning', default => 'gray'
                })->formatStateUsing(fn (string $state): string => __(SupportTicket::PRIORITIES[$state])),
                TextEntry::make('required_date')->label(__('Required by'))->date()->placeholder('—'),
                TextEntry::make('supportTicket.number')->label(__('Hardware ticket'))->placeholder(__('Direct approval')),
            ]),
            DetailLayout::keyValues(__('Approval'), 'heroicon-o-shield-check', [
                TextEntry::make('approval_person')->label(__('Approver'))->state(fn (ProcurementRequest $record): ?string => $record->approver?->name ?? $record->supportTicket?->approver?->name)->placeholder(__('Not selected yet')),
                TextEntry::make('approval_limit')->label(__('Net limit'))->state(fn (ProcurementRequest $record): string => Eur::format($record->supportTicket?->approval_limit_cents ?? $record->approval_limit_cents)),
                TextEntry::make('approval_decision')->label(__('Decided'))->state(fn (ProcurementRequest $record): ?string => collect([$record->supportTicket?->approval_decided_by_name ?? $record->approval_decided_by_name, ($record->supportTicket?->approval_decided_at ?? $record->approval_decided_at)?->timezone(config('infravo.timezone'))->format(Locales::dateTimeFormat())])->filter()->join(' · ') ?: null)->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Budget and SAP'), 'heroicon-o-banknotes', [
                TextEntry::make('sap_setup')->hiddenLabel()->state(__('SAP integration disabled – approvals are saved but not sent to SAP.'))
                    ->icon('heroicon-o-information-circle')->color('gray')->size(TextSize::Small)->visible(fn (): bool => ! ServiceLayerClient::enabled())->extraEntryWrapperAttributes(['class' => 'infravo-key-values-note']),
                TextEntry::make('budgetLine.name')->label(__('Budget line'))->visible(fn (ProcurementRequest $record): bool => $record->budgetLine !== null && Gate::allows('view', $record->budgetLine))->placeholder('—'),
                TextEntry::make('budget_remaining')->label(__('Available / afterwards'))->state(fn (ProcurementRequest $record): string => $record->budgetLine !== null && Gate::allows('view', $record->budgetLine) ? Eur::format($record->budgetLine->remainingCents()).' / '.Eur::format($record->budgetLine->remainingCents() - $record->total_cents) : '—'),
                TextEntry::make('cost_center')->label(__('Cost center'))->placeholder('—'),
                TextEntry::make('sap_request_doc_num')->label(__('SAP purchase request'))->placeholder('—'),
                TextEntry::make('sap_order_numbers')->label(__('SAP orders'))->state(fn (ProcurementRequest $record): string => collect($record->sap_orders)->pluck('DocNum')->join(', '))->placeholder('—'),
                TextEntry::make('sap_synced_at')->label(__('Last sync'))->dateTime(timezone: 'Europe/Berlin')->placeholder('—'),
                TextEntry::make('sap_last_error')->label(__('SAP error'))->color('danger')->visible(fn (ProcurementRequest $record): bool => filled($record->sap_last_error)),
            ])->visible(fn (): bool => ProcurementAccess::canReadAll(auth()->user())),
        ]);
    }

    private static function itemDescription(ProcurementRequestItem $item): HtmlString
    {
        $meta = collect([
            __(ProcurementRequestItem::CATEGORIES[$item->category]),
            $item->vendor_name,
            filled($item->offer_reference) ? __('Quote :reference', ['reference' => $item->offer_reference]) : null,
            DomainAccess::canRead(BudgetLine::class) && $item->budgetLine !== null && Gate::allows('view', $item->budgetLine)
                ? __('Budget :line', ['line' => static::budgetLineLabel($item->budgetLine)]) : null,
            ...(DomainAccess::canRead(Asset::class) ? $item->assets->pluck('asset_tag')->map(fn (string $tag): string => __('Device :tag', ['tag' => $tag]))->all() : []),
            ...(DomainAccess::canRead(Contract::class) ? $item->contracts->pluck('contract_number')->map(fn (string $number): string => __('Contract :number', ['number' => $number]))->all() : []),
        ])->filter()->join(' · ');

        return new HtmlString('<span class="infravo-line-item-title">'.e($item->description).'</span><span class="infravo-line-item-meta">'.e($meta).'</span>');
    }

    public static function statusHistory(): RepeatableEntry
    {
        return RepeatableEntry::make('statusLogs')->label(__('Status changes'))->hiddenLabel()
            ->state(function (ProcurementRequest $record): Collection {
                Gate::authorize('view', $record);

                return $record->statusLogs()->get();
            })->schema([
                TextEntry::make('created_at')->label(__('Time'))->dateTime(timezone: 'Europe/Berlin'),
                TextEntry::make('to_status')->label(__('Status'))->badge(),
                TextEntry::make('actor_name')->label(__('Decided by'))->placeholder('System'),
                TextEntry::make('comment')->label(__('Reason / comment'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('meta.total_cents')->label(__('Total net at decision'))->formatStateUsing(fn (int $state): string => Eur::format($state)),
            ])->columns(['default' => 1, 'md' => 2]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('number')->label(__('Request'))->searchable()->limit(16), TextColumn::make('title')->label(__('Requirement'))->searchable()->wrap(),
            TextColumn::make('requester.name')->label(__('Requester'))->visible(fn (): bool => Filament::getCurrentPanel()?->getId() !== 'support')->toggleable(),
            TextColumn::make('status')->label(__('Status'))->badge()->sortable(),
            TextColumn::make('total_cents')->label(__('Net'))->formatStateUsing(fn (int $state): string => Eur::format($state))->sortable(),
            TextColumn::make('required_date')->label(__('Required by'))->date()->sortable()->placeholder('—'),
        ])->defaultSort(fn (Builder $query, string $direction): Builder => $query->orderBy('procurement_requests.id', $direction))->filters([SelectFilter::make('status')->label(__('Status'))->options(ProcurementStatus::class)->multiple()])
            ->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()->visible(fn (): bool => static::hasPage('edit'))])->label(__('Actions'))->hiddenLabel()->iconButton()->color('gray')])->emptyStateHeading(__('No procurement requests yet'));
    }

    public static function getRelations(): array
    {
        return [
            TasksRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListProcurementRequests::route('/'), 'create' => Pages\CreateProcurementRequest::route('/create'), 'view' => Pages\ViewProcurementRequest::route('/{record}'), 'edit' => Pages\EditProcurementRequest::route('/{record}/edit')];
    }
}
