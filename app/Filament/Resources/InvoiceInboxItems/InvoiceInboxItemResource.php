<?php

namespace App\Filament\Resources\InvoiceInboxItems;

use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\InvoiceDocuments;
use App\Filament\Resources\InvoiceInboxItems\Pages\CreateInvoiceInboxItem;
use App\Filament\Resources\InvoiceInboxItems\Pages\ListInvoiceInboxItems;
use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceAttachments;
use App\InvoiceRouting;
use App\Locales;
use App\Models\InvoiceInboxFile;
use App\Models\InvoiceInboxItem;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class InvoiceInboxItemResource extends Resource
{
    protected static ?string $model = InvoiceInboxItem::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-stack';

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?string $recordTitleAttribute = 'original_filename';

    public static function getModelLabel(): string
    {
        return __('Invoice inbox');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Invoice inbox');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Import invoice'))->columns(1)->description(__('Upload the original. PDF text and e-invoices are read directly, scans only in the local OCR service. Nothing is approved or booked automatically.'))
                ->schema([FileUpload::make('original_file')->label(__('Invoice file'))->required()->storeFiles(false)->maxSize(10240)
                    ->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg', 'application/xml', 'text/xml', 'text/plain'])
                    ->helperText(__('PDF, PNG, JPEG or XML · up to 10 MB · OCR at most 20 pages'))])->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Tabs::make(__('Files'))->key('invoice-documents', isInheritable: false)->tabs(fn (InvoiceInboxItem $record): array => InvoiceDocuments::tabs($record))
                ->activeTab(fn (InvoiceInboxItem $record): int => $record->isEmailOriginal() ? $record->files->count() + 1 : max(1, ($record->files->search(fn (InvoiceInboxFile $file): bool => $file->id === $record->primary_file_id) ?: 0) + 1))
                ->extraAttributes(fn (InvoiceInboxItem $record): array => ['class' => 'infravo-invoice-tabs', ...($record->hasPendingFileAttachments() ? ['wire:poll.3s' => 'refreshExtraction'] : [])], merge: true),
            Section::make(__('Detected line items'))->description(__('Line items from structured invoice XML; the budget split is set during the review.'))->schema([ViewEntry::make('line_items')->hiddenLabel()->view('filament.components.invoice-line-items')])->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true) && ! empty($record->suggested_data['line_items'])),
            Section::make(__('Extracted text'))->collapsed()->collapsible()->schema([
                TextEntry::make('extracted_text')->hiddenLabel()->placeholder(__('No text available yet.'))->extraAttributes(['class' => 'whitespace-pre-wrap break-words text-sm']),
            ]),
        ], aside: [DetailLayout::keyValues(__('Inbox entry'), 'heroicon-o-inbox', [
            TextEntry::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(InvoiceInboxItem::STATUSES[$state])),
            TextEntry::make('source')->label(__('Received via'))->formatStateUsing(fn (string $state): string => $state === 'mailbox' ? 'Microsoft 365' : __('File upload')),
            TextEntry::make('received_at')->label(__('Received'))->dateTime(),
            TextEntry::make('sender')->label(__('Sender'))->placeholder('—'),
            TextEntry::make('subject')->label(__('Subject'))->placeholder('—'),
            TextEntry::make('department.name')->label(__('Department'))->visible(fn (InvoiceInboxItem $record): bool => $record->department_id !== null),
            TextEntry::make('suggestedApprover.name')->label(__('Approver'))->visible(fn (InvoiceInboxItem $record): bool => $record->suggested_approver_id !== null),
            TextEntry::make('routingRule.context')->label(__('Recognition'))->formatStateUsing(fn (string $state): string => __(InvoiceRouting::CONTEXTS[$state]))
                ->visible(fn (InvoiceInboxItem $record): bool => $record->routing_rule_id !== null),
            TextEntry::make('splitFrom.original_filename')->label(__('Split from'))->placeholder('—')
                ->url(fn (InvoiceInboxItem $record): ?string => $record->split_from_id ? static::getUrl('view', ['record' => $record->split_from_id]) : null)
                ->visible(fn (InvoiceInboxItem $record): bool => $record->split_from_id !== null),
            ViewEntry::make('split_entries')->label(__('Split entries'))->view('filament.components.invoice-split-entries')
                ->visible(fn (InvoiceInboxItem $record): bool => $record->splits()->exists()),
            TextEntry::make('error')->label(__('Notice'))->color('danger')->visible(fn (InvoiceInboxItem $record): bool => filled($record->error)),
        ]),
            ViewEntry::make('field_mapping_warnings')->hiddenLabel()->view('filament.components.invoice-field-mapping')->viewData(['showEvidence' => false])
                ->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true) && ! empty($record->suggested_data['_extraction']['warnings'])),
            Section::make(__('Detected details'))->extraAttributes(fn (InvoiceInboxItem $record): array => $record->isExtracting() ? ['wire:poll.3s' => 'refreshExtraction', 'aria-busy' => 'true'] : ['aria-busy' => 'false'])
                ->description(fn (InvoiceInboxItem $record): ?string => $record->files->count() > 1 ? __('Main document: :file', ['file' => $record->original_filename]) : null)->schema([
                    ViewEntry::make('extraction_status')->hiddenLabel()->view('filament.components.invoice-extraction-status')->columnSpanFull()
                        ->visible(fn (InvoiceInboxItem $record): bool => ! in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.supplier_name')->label(__('Invoicing party'))->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.reference')->label(__('Document number'))->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.net_eur')->numeric(decimalPlaces: 2, locale: fn (): string => Locales::current())->label(__('Net (original currency)'))->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.gross_eur')->numeric(decimalPlaces: 2, locale: fn (): string => Locales::current())->label(__('Gross (original currency)'))->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.vat_eur')->numeric(decimalPlaces: 2, locale: fn (): string => Locales::current())->label(__('VAT (original currency)'))->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.source_currency')->label(__('Currency'))->placeholder(__('Please check'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.issued_on')->label(__('Document date'))->date()->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.payment_due_on')->label(__('Payment due date'))->date()->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.service_on')->label(__('Service date'))->date()->placeholder(__('Not detected'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                    TextEntry::make('suggested_data.credit_note')->label(__('Credit note detected'))->formatStateUsing(fn ($state): string => $state ? __('Yes · check the offsetting entry') : __('No'))->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true)),
                ])->columns(['default' => 1, 'sm' => 2, 'xl' => 1])->compact(),
            ViewEntry::make('field_mapping')->hiddenLabel()->view('filament.components.invoice-field-mapping')->viewData(['showWarnings' => false])
                ->visible(fn (InvoiceInboxItem $record): bool => in_array($record->status, ['review', 'converted'], true) && ! empty($record->suggested_data['_extraction']['evidence'])),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('received_at', 'desc')->poll('15s')->columns([
            TextColumn::make('original_filename')->label(__('Document'))->searchable()->limit(45)->icon('heroicon-o-document-text')
                ->description(fn (InvoiceInboxItem $record): ?string => $record->source === 'mailbox' ? $record->subject : null),
            TextColumn::make('files_count')->label(__('Files'))->counts('files')->numeric()->alignCenter()->formatStateUsing(fn (int $state): int => max(1, $state)),
            TextColumn::make('media_count')->label(__('Embedded'))->counts(['media' => fn (Builder $query): Builder => $query->where('collection_name', InvoiceAttachments::COLLECTION)])
                ->numeric()->alignCenter()->formatStateUsing(fn (int $state): string => $state > 0 ? (string) $state : '—'),
            TextColumn::make('suggested_data.supplier_name')->label(__('Provider'))->placeholder(__('Not detected yet')),
            TextColumn::make('suggested_data.reference')->label(__('Document number'))->placeholder('—'),
            TextColumn::make('department.name')->label(__('Department'))->placeholder(__('Not assigned yet'))->toggleable(),
            TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(InvoiceInboxItem::STATUSES[$state]))
                ->color(fn (string $state): string => match ($state) {
                    'review' => 'warning', 'failed' => 'danger', 'converted' => 'success', default => 'gray'
                }),
            TextColumn::make('source')->label(__('Received via'))->formatStateUsing(fn (string $state): string => $state === 'mailbox' ? 'Microsoft 365' : __('File upload')),
            TextColumn::make('received_at')->label(__('Received'))->dateTime()->sortable(),
        ])->filters([SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(InvoiceInboxItem::STATUSES))])
            ->recordActions([ActionGroup::make([ViewAction::make()->label(__('Check'))])->iconButton()])
            ->emptyStateHeading(__('Invoice inbox ready'))->emptyStateDescription(__('Upload an invoice or connect the Microsoft 365 mailbox in the settings.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListInvoiceInboxItems::route('/'), 'create' => CreateInvoiceInboxItem::route('/create'),
            'view' => ViewInvoiceInboxItem::route('/{record}')];
    }
}
