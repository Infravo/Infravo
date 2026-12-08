<?php

namespace App\Filament\Resources\DeviceHandovers;

use App\DomainAccess;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\Resources\DeviceHandovers\Pages\CreateDeviceHandover;
use App\Filament\Resources\DeviceHandovers\Pages\EditDeviceHandover;
use App\Filament\Resources\DeviceHandovers\Pages\ListDeviceHandovers;
use App\Filament\Resources\DeviceHandovers\Pages\ViewDeviceHandover;
use App\LocalDate;
use App\Locales;
use App\Models\Asset;
use App\Models\DeviceHandover;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class DeviceHandoverResource extends Resource
{
    protected static ?string $model = DeviceHandover::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'recipient_name';

    public static function getNavigationLabel(): string
    {
        return __('Handover protocols');
    }

    public static function getModelLabel(): string
    {
        return __('Handover protocol');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Handover protocols');
    }

    public static function canViewAny(): bool
    {
        return DomainAccess::canRead(DeviceHandover::class);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withCount('assets');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Handover'))->description(__('Creates a protocol for printing. After it has been signed, the scan is uploaded to the protocol.'))->schema([
                Select::make('kind')->label(__('Type'))->options(Locales::labels(DeviceHandover::KINDS))->required()->default('issue'),
                OperationsForms::date('handed_over_on')->label(__('Handover date'))->required()->default(LocalDate::today()->toDateString()),
                Select::make('user_id')->label(__('User account'))->searchable()->live()
                    ->getSearchResultsUsing(fn (string $search): array => User::query()->people()->where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => User::find($value)?->name)
                    ->afterStateUpdated(fn (mixed $state, Set $set) => filled($state) ? $set('recipient_name', User::find($state)?->name) : null),
                TextInput::make('recipient_name')->label(__('Name of the person'))->required()->maxLength(255),
                Select::make('asset_ids')->label(__('Devices'))->multiple()->searchable()->maxItems(50)->columnSpanFull()
                    ->visible(fn (): bool => DomainAccess::canRead(Asset::class))
                    ->options(fn (): array => Asset::query()->orderBy('asset_tag')->limit(50)->get()->mapWithKeys(fn (Asset $asset): array => [$asset->id => $asset->asset_tag.' · '.$asset->name])->all())
                    ->getSearchResultsUsing(fn (string $search): array => Asset::query()->where(fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('asset_tag', 'like', '%'.$search.'%')->orWhere('serial_number', 'like', '%'.$search.'%'))
                        ->orderBy('asset_tag')->limit(50)->get()->mapWithKeys(fn (Asset $asset): array => [$asset->id => $asset->asset_tag.' · '.$asset->name])->all())
                    ->getOptionLabelsUsing(fn (array $values): array => Asset::query()->whereKey($values)->get()->mapWithKeys(fn (Asset $asset): array => [$asset->id => $asset->asset_tag.' · '.$asset->name])->all()),
                Textarea::make('note')->label(__('Remarks'))->rows(3)->maxLength(5000)->columnSpanFull(),
            ])->columns(2)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Devices'))->icon('heroicon-o-computer-desktop')->schema([
                RepeatableEntry::make('assets')->hiddenLabel()->schema([
                    TextEntry::make('asset_tag')->label(__('Inventory no.')), TextEntry::make('name')->label(__('Device')),
                    TextEntry::make('serial_number')->label(__('Serial number'))->placeholder('—'), TextEntry::make('included_accessories')->label(__('Accessories'))->placeholder('—'),
                ])->columns(4),
            ]),
            Section::make(__('Signed protocol'))->icon('heroicon-o-paper-clip')->schema([OperationsAttachmentActions::entry()->hiddenLabel()]),
        ], aside: [
            DetailLayout::keyValues(__('Protocol'), 'heroicon-o-clipboard-document-check', [
                TextEntry::make('number')->label(__('Number'))->copyable(),
                TextEntry::make('kind')->label(__('Type'))->formatStateUsing(fn (string $state): string => __(DeviceHandover::KINDS[$state] ?? $state))->badge()->color('gray'),
                TextEntry::make('recipient_name')->label(__('Person')),
                TextEntry::make('handed_over_on')->label(__('Date'))->date(),
                TextEntry::make('signed_at')->label(__('Signed'))->dateTime(timezone: 'Europe/Berlin')->placeholder(__('Not uploaded yet')),
                TextEntry::make('createdBy.name')->label(__('Created by'))->placeholder('—'),
                TextEntry::make('note')->label(__('Remarks'))->placeholder('—'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort(fn (Builder $query, string $direction): Builder => $query->orderBy('device_handovers.id', $direction))->columns([
            TextColumn::make('number')->label(__('Number'))->state(fn (DeviceHandover $record): string => $record->number),
            TextColumn::make('kind')->label(__('Type'))->formatStateUsing(fn (string $state): string => __(DeviceHandover::KINDS[$state] ?? $state))->badge()->color('gray'),
            TextColumn::make('recipient_name')->label(__('Person'))->searchable()->sortable(),
            TextColumn::make('handed_over_on')->label(__('Date'))->date()->sortable(),
            TextColumn::make('assets_count')->label(__('Devices'))->sortable(),
            TextColumn::make('signed_at')->label(__('Status'))->badge()->state(fn (DeviceHandover $record): string => $record->isSigned() ? __('Signed') : __('Signature pending'))
                ->color(fn (DeviceHandover $record): string => $record->isSigned() ? 'success' : 'warning'),
        ])->filters([
            SelectFilter::make('kind')->label(__('Type'))->options(Locales::labels(DeviceHandover::KINDS)),
            TernaryFilter::make('signed')->label(__('Signed'))->queries(true: fn (Builder $query) => $query->whereNotNull('signed_at'), false: fn (Builder $query) => $query->whereNull('signed_at')),
        ])->recordActions([ActionGroup::make([ViewAction::make(), EditAction::make()])->iconButton()])
            ->emptyStateHeading(__('No handover protocols yet'))->emptyStateDescription(__('Create protocols for device issues and returns, print them and file the signed scan.'));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDeviceHandovers::route('/'),
            'create' => CreateDeviceHandover::route('/create'),
            'view' => ViewDeviceHandover::route('/{record}'),
            'edit' => EditDeviceHandover::route('/{record}/edit'),
        ];
    }
}
