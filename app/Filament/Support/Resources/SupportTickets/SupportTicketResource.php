<?php

namespace App\Filament\Support\Resources\SupportTickets;

use App\ApplicationSettings;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Filament\Support\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Filament\Support\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Support\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Filament\SupportTicketComments;
use App\Locales;
use App\Models\Asset;
use App\Models\SoftwareProduct;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Outline\OutlineClient;
use App\SupportAccess;
use App\TicketAssets;
use App\TicketSoftware;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class SupportTicketResource extends Resource
{
    protected static ?string $model = SupportTicket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static ?string $slug = 'tickets';

    protected static ?string $recordTitleAttribute = 'subject';

    public static function getModelLabel(): string
    {
        return __('Ticket');
    }

    public static function getPluralModelLabel(): string
    {
        return __('My tickets');
    }

    public static function canViewAny(): bool
    {
        return auth()->user() instanceof User && SupportAccess::isEmployee(auth()->user());
    }

    public static function canCreate(): bool
    {
        return auth()->user() instanceof User && SupportAccess::canCreateOwn(auth()->user());
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('requester_id', auth()->id())->with(['requester', 'assignee', 'approver']);
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Your issue'))->schema([
                TextInput::make('subject')->label(__('Subject'))->required()->maxLength(255)->live(debounce: 800)->columnSpanFull(),
                View::make('filament.components.outline-suggestions')->columnSpanFull()
                    ->viewData(fn (Get $get): array => ['articles' => static::knowledgeSuggestions((string) $get('subject'), Filament::getCurrentPanel()->getId() === 'support'), 'heading' => __('Maybe this already helps')]),
                RichEditor::make('description')->label(__('Description'))->required()->minHeight('9rem')->maxHeight('25rem')->fileAttachments(false)
                    ->toolbarButtons([['bold', 'italic'], ['bulletList', 'orderedList'], ['undo', 'redo']])->columnSpanFull(),
                FileUpload::make('attachment_files')->label(__('Attachments'))->multiple()->maxFiles(5)->storeFiles(false)
                    ->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg'])->maxSize(10240)->columnSpanFull()
                    ->helperText(__('Optional: screenshots or PDFs, up to 5 files of 10 MB each. Only you and IT can see them.')),
            ]),
        ], aside: [
            FormLayout::section(__('Classification'))->schema([
                Select::make('category')->label(__('Category'))->options(Locales::labels(SupportTicket::CATEGORIES))->required()->live()->validationMessages(['required' => __('Please select a category.'), 'in' => __('Please select a valid category.')])
                    ->helperText(function (Get $get): ?string {
                        if ($get('category') !== 'hardware') {
                            return null;
                        }
                        $approver = auth()->user()?->supportApprover;

                        return $approver !== null && SupportAccess::isApprover($approver)
                            ? __('Approval by :name. IT processing only starts after approval.', ['name' => $approver->name])
                            : __('No manager with approval authority has been assigned yet. The hardware approval stays pending until one is assigned.');
                    }),
                Select::make('priority')->label(__('Priority'))->options(Locales::labels(SupportTicket::PRIORITIES))->default('normal')->required(),
                Select::make('asset_ids')->label(__('Affected devices'))->multiple()->searchable()->preload()->default([])->maxItems(50)
                    ->options(fn (): array => TicketAssets::options(Filament::getCurrentPanel()->getId() === 'support'))
                    ->helperText(__('Optional. In the employee panel your assigned devices are available.'))->columnSpanFull(),
                Select::make('software_ids')->label(__('Affected software'))->multiple()->searchable()->preload()->default([])->maxItems(50)
                    ->options(fn (): array => TicketSoftware::options(Filament::getCurrentPanel()->getId() === 'support'))
                    ->helperText(__('Optional: software your issue is about.'))->columnSpanFull(),
            ])->columns(1),
        ]);
    }

    /**
     * Employees only get articles from the shared collection; IT searches all readable collections.
     *
     * @return list<array{title:string, url:string, context:string}>
     */
    public static function knowledgeSuggestions(string $query, bool $employeeContext): array
    {
        $collection = app(ApplicationSettings::class)->values()['outline_public_collection_id'];
        if ($employeeContext && blank($collection)) {
            return [];
        }

        return app(OutlineClient::class)->suggestions($query, $employeeContext ? $collection : null);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Matching articles'))->icon('heroicon-o-book-open')
                ->visible(fn (SupportTicket $record): bool => Filament::getCurrentPanel()->getId() === 'infravo' && OutlineClient::enabled() && static::knowledgeSuggestions($record->subject, false) !== [])
                ->schema([View::make('filament.components.outline-suggestions')->viewData(fn (SupportTicket $record): array => ['articles' => static::knowledgeSuggestions($record->subject, false), 'heading' => __('From the knowledge base')])]),
            Section::make(__('Affected devices'))->icon('heroicon-o-computer-desktop')->visible(fn (SupportTicket $record): bool => $record->assets()->exists())->schema([
                RepeatableEntry::make('assets')->hiddenLabel()->schema([
                    TextEntry::make('asset_tag')->label(__('Asset tag')), TextEntry::make('name')->label(__('Device'))
                        ->url(fn (Asset $record): ?string => Filament::getCurrentPanel()->getId() === 'infravo' && Gate::allows('view', $record)
                            ? AssetResource::getUrl('view', ['record' => $record]) : null),
                ])->columns(2),
            ]),
            Section::make(__('Affected software'))->icon('heroicon-o-squares-2x2')->visible(fn (SupportTicket $record): bool => $record->softwareProducts()->exists())->schema([
                RepeatableEntry::make('softwareProducts')->hiddenLabel()->schema([
                    TextEntry::make('name')->label(__('Software'))
                        ->url(fn (SoftwareProduct $record): ?string => Filament::getCurrentPanel()->getId() === 'infravo' && Gate::allows('view', $record)
                            ? SoftwareProductResource::getUrl('view', ['record' => $record]) : null),
                    TextEntry::make('vendor')->label(__('Manufacturer'))->placeholder('—'),
                ])->columns(2),
            ]),
            Section::make(__('Description'))->icon('heroicon-o-chat-bubble-bottom-center-text')->schema([
                TextEntry::make('subject')->label(__('Subject'))->hiddenLabel()->weight(FontWeight::SemiBold),
                TextEntry::make('description')->label(__('Description'))->hiddenLabel()->html(),
            ]),
            Section::make(__('Attachments'))->icon('heroicon-o-paper-clip')->visible(fn (SupportTicket $record): bool => $record->media()->where('collection_name', 'attachments')->exists())
                ->schema([OperationsAttachmentActions::entry()->hiddenLabel()]),
            Section::make(__('Linked procurement requirement'))->icon('heroicon-o-shopping-cart')->visible(fn (SupportTicket $record): bool => $record->procurementRequest()->exists())
                ->description(__('The manager approval covers these items and the amount. Changes to the requirement reset the decision.'))
                ->schema([ViewEntry::make('procurement_summary')->hiddenLabel()
                    ->state(fn (SupportTicket $record) => $record->procurementRequest)
                    ->view('filament.components.procurement-approval-summary')]),
            Section::make()->schema([
                Livewire::make(SupportTicketComments::class, fn (SupportTicket $record): array => ['ticketId' => $record->id])
                    ->key(fn (SupportTicket $record): string => 'support-ticket-comments-'.$record->id),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Ticket'), 'heroicon-o-lifebuoy', [
                TextEntry::make('number')->label(__('Ticket number'))->copyable(),
                TextEntry::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(SupportTicket::STATUSES[$state]))
                    ->color(fn (string $state): string => SupportTicket::STATUS_COLORS[$state]),
                TextEntry::make('priority')->label(__('Priority'))->badge()->color(fn (string $state): string => match ($state) {
                    'urgent' => 'danger', 'high' => 'warning', default => 'gray'
                })->formatStateUsing(fn (string $state): string => __(SupportTicket::PRIORITIES[$state])),
                TextEntry::make('category')->label(__('Category'))->formatStateUsing(fn (string $state): string => __(SupportTicket::CATEGORIES[$state]))->placeholder(__('Not assigned')),
                TextEntry::make('requester.name')->label(__('Requester')),
                TextEntry::make('assignee.name')->label(__('Responsible'))->placeholder(__('Not yet assigned')),
                TextEntry::make('created_at')->label(__('Created'))->dateTime(timezone: 'Europe/Berlin'),
                TextEntry::make('updated_at')->label(__('Last updated'))->dateTime(timezone: 'Europe/Berlin'),
            ]),
            DetailLayout::keyValues(__('Hardware approval'), 'heroicon-o-shield-check', [
                TextEntry::make('approval_status')->label(__('Approval'))->badge()->formatStateUsing(fn (SupportTicket $record): string => $record->approvalLabel())
                    ->color(fn (string $state): string => match ($state) {
                        'approved' => 'success', 'rejected' => 'danger', default => 'warning'
                    }),
                TextEntry::make('approver.name')->label(__('Head of department'))->placeholder(__('No manager assigned yet')),
                TextEntry::make('approval_decided_by_name')->label(__('Decided by'))->placeholder(__('No decision yet')),
                TextEntry::make('approval_decided_at')->label(__('Decided on'))->dateTime(timezone: 'Europe/Berlin')->placeholder('—'),
                TextEntry::make('approval_reason')->label(__('Reason / comment'))->inlineLabel(false)->visible(fn (SupportTicket $record): bool => filled($record->approval_reason)),
            ])->description(__('Hardware requests need approval from the responsible head of department before IT processing.'))
                ->visible(fn (SupportTicket $record): bool => $record->category === 'hardware'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('updated_at', 'desc')->columns([
            TextColumn::make('number')->label(__('Ticket'))->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('id', $direction)),
            TextColumn::make('status')->label(__('Status'))->badge()->formatStateUsing(fn (string $state): string => __(SupportTicket::STATUSES[$state]))
                ->color(fn (string $state): string => SupportTicket::STATUS_COLORS[$state]),
            TextColumn::make('subject')->label(__('Subject'))->searchable()->wrap(),
            TextColumn::make('category')->label(__('Category'))->formatStateUsing(fn (string $state): string => __(SupportTicket::CATEGORIES[$state]))->placeholder(__('Not assigned'))->sortable(),
            TextColumn::make('approval_status')->label(__('Approval'))->badge()->formatStateUsing(fn (SupportTicket $record): string => $record->approvalLabel())
                ->color(fn (string $state): string => match ($state) {
                    'approved' => 'success', 'rejected' => 'danger', default => 'warning'
                })->placeholder(__('Not required')),
            TextColumn::make('priority')->label(__('Priority'))->formatStateUsing(fn (string $state): string => __(SupportTicket::PRIORITIES[$state])),
            TextColumn::make('updated_at')->label(__('Last updated'))->dateTime(timezone: 'Europe/Berlin')->sortable(),
        ])->filters([SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(SupportTicket::STATUSES)),
            SelectFilter::make('category')->label(__('Category'))->options(Locales::labels(SupportTicket::CATEGORIES)),
            SelectFilter::make('approval_status')->label(__('Hardware approval'))->options(Locales::labels(SupportTicket::APPROVAL_STATUSES))])
            ->recordActions([ActionGroup::make([ViewAction::make()])->label(__('Actions'))->button()->color('gray')])
            ->emptyStateHeading(__('No tickets yet'))->emptyStateDescription(__('Create a ticket if you need support.'));
    }

    public static function getPages(): array
    {
        return ['index' => ListSupportTickets::route('/'), 'create' => CreateSupportTicket::route('/create'), 'view' => ViewSupportTicket::route('/{record}')];
    }
}
