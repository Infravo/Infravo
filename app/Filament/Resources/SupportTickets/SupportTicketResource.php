<?php

namespace App\Filament\Resources\SupportTickets;

use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\SupportTickets\Pages\CreateSupportTicket;
use App\Filament\Resources\SupportTickets\Pages\EditSupportTicket;
use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Filament\Resources\SupportTickets\RelationManagers\TasksRelationManager;
use App\Filament\Support\Resources\SupportTickets\SupportTicketResource as EmployeeTicketResource;
use App\Locales;
use App\Models\SupportTicket;
use App\SupportAccess;
use App\TicketAssets;
use App\TicketSoftware;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class SupportTicketResource extends Resource
{
    protected static ?string $model = SupportTicket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?string $recordTitleAttribute = 'subject';

    protected static ?int $navigationSort = 5;

    public static function getModelLabel(): string
    {
        return __('Ticket');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Tickets');
    }

    public static function canViewAny(): bool
    {
        return auth()->user() !== null && SupportAccess::canReadAll(auth()->user());
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && parent::canView($record);
    }

    public static function canCreate(): bool
    {
        return auth()->user() !== null && SupportAccess::canCreateInfravo(auth()->user());
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['requester', 'assignee', 'approver']);

        return static::canViewAny() ? $query : $query->whereRaw('1 = 0');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Issue'))->schema([
                TextEntry::make('number')->label(__('Ticket number')), TextEntry::make('requester.name')->label(__('Requester')),
                TextEntry::make('subject')->label(__('Subject'))->columnSpanFull(),
                TextEntry::make('description')->label(__('Description'))->html()->extraAttributes(['class' => 'max-h-64 overflow-y-auto'])->columnSpanFull(),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
        ], aside: [
            FormLayout::section(__('Processing'))->schema([
                Select::make('asset_ids')->label(__('Affected devices'))->multiple()->searchable()->preload()->maxItems(50)
                    ->default(fn (SupportTicket $record): array => $record->assets()->pluck('assets.id')->all())
                    ->options(fn (): array => TicketAssets::options(false))->columnSpanFull(),
                Select::make('software_ids')->label(__('Affected software'))->multiple()->searchable()->preload()->maxItems(50)
                    ->default(fn (SupportTicket $record): array => $record->softwareProducts()->pluck('software_products.id')->all())
                    ->options(fn (SupportTicket $record): array => TicketSoftware::options(false, $record->softwareProducts()->pluck('software_products.id')->all()))->columnSpanFull(),
                Select::make('category')->label(__('Category'))->options(Locales::labels(SupportTicket::CATEGORIES))
                    ->required(fn (SupportTicket $record): bool => $record->category !== null)->placeholder(__('Not assigned'))
                    ->disabled(fn (SupportTicket $record): bool => $record->category === 'hardware')
                    ->helperText(__('Hardware requests still require approval.')),
                Select::make('status')->label(__('Status'))->options(fn (SupportTicket $record): array => Locales::labels($record->availableStatuses()))
                    ->getOptionLabelUsing(fn (?string $value): ?string => isset(SupportTicket::STATUSES[$value]) ? __(SupportTicket::STATUSES[$value]) : null)->required()
                    ->helperText(fn (SupportTicket $record): ?string => $record->category === 'hardware' && $record->approval_status !== 'approved' ? __('Processing and resolving are only possible after approval. Rejected requests can be closed.') : null),
                Select::make('priority')->label(__('Priority'))->options(Locales::labels(SupportTicket::PRIORITIES))->required(),
                OperationsForms::users('assignee_id', __('Responsible agent'))->options(fn (?SupportTicket $record): array => OperationsForms::userOptions(SupportAccess::assigneeOptions(), $record?->assignee_id))->placeholder(__('Not yet assigned')),
            ])->columns(1)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return EmployeeTicketResource::infolist($schema);
    }

    public static function table(Table $table): Table
    {
        $table = EmployeeTicketResource::table($table);

        return $table->columns([
            ...$table->getColumns(),
            TextColumn::make('requester.name')->label(__('Requester'))->searchable(),
            TextColumn::make('assignee.name')->label(__('Responsible'))->placeholder(__('Not yet assigned')),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()])->label(__('Actions'))->button()->color('gray')])
            ->emptyStateHeading(__('No tickets yet'))->emptyStateDescription(__('Requests from the employee panel and tickets created here appear in this overview.'));
    }

    public static function getRelations(): array
    {
        return [
            TasksRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListSupportTickets::route('/'), 'create' => CreateSupportTicket::route('/create'), 'view' => ViewSupportTicket::route('/{record}'), 'edit' => EditSupportTicket::route('/{record}/edit')];
    }
}
