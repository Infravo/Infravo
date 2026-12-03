<?php

namespace App\Filament\Resources\IpAddresses;

use App\Filament\FormLayout;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\IpAddresses\Pages\CreateIpAddress;
use App\Filament\Resources\IpAddresses\Pages\EditIpAddress;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\IpAddresses\Pages\ViewIpAddress;
use App\IpAllocation;
use App\IpNetwork;
use App\Locales;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Subnet;
use Asignua\FilamentSpreadsheetGrid\Columns\GridColumn;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use UnitEnum;

class IpAddressResource extends Resource
{
    protected static ?string $model = IpAddress::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServer;

    protected static string|UnitEnum|null $navigationGroup = 'IP Address Management';

    protected static ?string $recordTitleAttribute = 'address';

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['address', 'hostname', 'function', 'mac_address', 'asset.name', 'asset.network_name'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('Subnet') => $record->subnet === null ? null : $record->subnet->name.' ('.$record->subnet->cidr.')',
            __('Device') => $record->asset?->name ?? $record->hostname,
        ]);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['subnet', 'asset']);
    }

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('IP address');
    }

    public static function getPluralModelLabel(): string
    {
        return __('IP addresses');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('IP address'))->icon(Heroicon::OutlinedGlobeAlt)->schema([
                Select::make('subnet_id')->label(__('Subnet'))->options(fn (): array => static::subnetOptions())
                    ->disabled(fn (?IpAddress $record): bool => $record !== null && (! Gate::allows('viewAny', Subnet::class) || ! Gate::allows('view', $record->subnet)))
                    ->validatedWhenNotDehydrated(false)
                    ->placeholder(fn (?IpAddress $record): string => $record?->subnet->cidr ?? __('Select a subnet'))
                    ->searchable()->preload()->required()->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => static::updateAddressSuggestion($get, $set, $operation)),
                Select::make('allocation_type')->label(__('Allocation type'))->options(Locales::labels(IpAddress::ALLOCATION_TYPES))
                    ->default(fn (string $operation): ?string => $operation === 'create' ? 'static' : null)
                    ->placeholder(__('Not set'))->required(fn (string $operation): bool => $operation === 'create')->live()
                    ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => static::updateAddressSuggestion($get, $set, $operation)),
                TextInput::make('address')->label(__('IP address'))->required()->maxLength(64)
                    ->helperText(fn (Get $get, string $operation): string => static::addressSuggestionMessage($get, $operation)),
                Select::make('status')->label(__('Status'))->options(Locales::labels(IpAddress::STATUSES))->default('available')->required(),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Network details'))->icon(Heroicon::OutlinedServer)->schema([
                Select::make('asset_id')->label(__('Device'))->required(fn (Get $get): bool => blank($get('hostname')))->searchable()->live()
                    ->options(fn (Get $get, ?IpAddress $record): array => static::assetOptions($get, $record))
                    ->getSearchResultsUsing(fn (string $search, Get $get, ?IpAddress $record): array => static::assetOptions($get, $record, $search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => ($asset = Asset::query()->find($value)) === null ? null : static::assetLabel($asset))
                    ->afterStateHydrated(function (Select $component, ?IpAddress $record): void {
                        if ($record !== null && $component->getState() === null) {
                            $component->state($record->asset?->getKey());
                        }
                    })
                    ->helperText(__('Only devices without an IP address whose device type is allowed in the selected subnet. For a host that is not in the inventory, enter its hostname instead.'))
                    ->disabled(fn (): bool => ! Gate::allows('viewAny', Asset::class))->validatedWhenNotDehydrated(false),
                TextInput::make('mac_address')->label(__('MAC address'))->maxLength(17)->rules(['nullable', 'mac_address'])
                    ->placeholder('02:00:00:00:00:01'),
                TextInput::make('hostname')->label(__('Hostname'))->maxLength(255)->live(onBlur: true)
                    ->helperText(__('For hosts that are not devices in the inventory. A linked device shows its own network name.')),
                TextInput::make('function')->label(__('Function'))->maxLength(500),
                Textarea::make('note')->label(__('Note'))->rows(2)->maxLength(10000)->columnSpanFull(),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('IP address'))->schema([
                TextEntry::make('address')->label(__('IP address'))->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('subnet.cidr')->label(__('Subnet'))->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('allocation_type')->label(__('Allocation type'))->formatStateUsing(fn (string $state): string => __(IpAddress::ALLOCATION_TYPES[$state]))->placeholder(__('Not set'))->badge(),
                TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn (string $state): string => __(IpAddress::STATUSES[$state]))->badge(),
            ])->columns(['default' => 1, 'sm' => 2])->columnSpanFull(),
            Section::make(__('Network details'))->schema([
                TextEntry::make('asset.name')->label(__('Device'))->placeholder('—')
                    ->url(fn (IpAddress $record): ?string => static::assetUrl($record)),
                TextEntry::make('mac_address')->label(__('MAC address'))->placeholder('—')->copyable()->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('hostname')->label(__('Hostname'))->state(fn (IpAddress $record): ?string => $record->asset?->network_name ?: $record->hostname)->placeholder('—')->copyable(),
                TextEntry::make('function')->label(__('Function'))->placeholder('—'),
            ])->columns(['default' => 1, 'sm' => 2]),
            Section::make(__('Notes'))->schema([
                TextEntry::make('note')->label(__('Note'))->placeholder('—')->columnSpanFull(),
            ])->columns(1),
        ])->columns(['default' => 1, 'xl' => 2]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('address')
            ->toolbarActions([
                Action::make('spreadsheetGrid')
                    ->view('spreadsheet-grid::toolbar', fn (ListIpAddresses $livewire): array => [
                        'config' => $livewire->spreadsheetGridClientConfig(),
                    ]),
                BulkActionGroup::make([static::deleteBulkAction()]),
            ])
            ->recordUrl(function (IpAddress $record, ListIpAddresses $livewire): ?string {
                if ($livewire->isSpreadsheetGridActive()) {
                    return null;
                }

                foreach (['view', 'edit'] as $page) {
                    if (static::{'can'.ucfirst($page)}($record)) {
                        return static::getUrl($page, ['record' => $record]);
                    }
                }

                return null;
            })->columns([
                TextColumn::make('address')->label(__('IP address'))->extraCellAttributes(['class' => 'ifv-mono'])->searchable(query: function (Builder $query, string $search): Builder {
                    try {
                        return $query->where('address', IpNetwork::address($search));
                    } catch (InvalidArgumentException) {
                        return $query->where('address', 'like', '%'.$search.'%');
                    }
                })->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy($query->getModel()->qualifyColumn('address_sort'), $direction)),
                TextColumn::make('subnet.name')->label(__('Subnet'))->searchable()->sortable(),
                GridColumn::make('status')->label(__('Status'))->select(Locales::labels(IpAddress::STATUSES))->required(),
                GridColumn::make('allocation_type')->label(__('Allocation type'))->select(['' => __('Not set'), ...Locales::labels(IpAddress::ALLOCATION_TYPES)]),
                TextColumn::make('asset.name')->label(__('Device'))->placeholder('—')->searchable()->sortable()
                    ->url(fn (IpAddress $record): ?string => static::assetUrl($record)),
                GridColumn::make('hostname')->label(__('Hostname'))->maxLength(255)->searchable()->sortable()->toggleable(),
                GridColumn::make('function')->label(__('Function'))->maxLength(500)->searchable()->toggleable(),
                GridColumn::make('mac_address')->label(__('MAC address'))->maxLength(17)->rules(['nullable', 'mac_address'])->searchable()->sortable()->toggleable()->extraCellAttributes(['class' => 'ifv-mono']),
                GridColumn::make('note')->label(__('Note'))->maxLength(10000)->searchable()->toggleable(isToggledHiddenByDefault: true),
            ])->filters([
                SelectFilter::make('subnet')->label(__('Subnet'))->multiple()->searchable()->preload()
                    ->relationship('subnet', 'name', fn (Builder $query): Builder => $query->orderBy('name')->orderBy('cidr'))
                    ->getOptionLabelFromRecordUsing(fn (Subnet $record): string => $record->name.' ('.$record->cidr.')')
                    ->visible(fn (): bool => Gate::allows('viewAny', Subnet::class) && Gate::allows('view', new Subnet)),
                SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(IpAddress::STATUSES)),
                SelectFilter::make('allocation_type')->label(__('Allocation type'))->options(Locales::labels(IpAddress::ALLOCATION_TYPES)),
            ])->recordActions([
                ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                    ->label(__('Actions'))->button()->color('gray'),
            ])
            ->emptyStateHeading(__('No IP addresses yet'))->emptyStateDescription(__('Record individual addresses or import a list (XLSX, CSV or TSV); each address is assigned to its subnet automatically.'));
    }

    /** Deletes the selected addresses; those still assigned to a device are kept and counted in the message. */
    public static function deleteBulkAction(): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->missingBulkProcessingFailureNotificationMessage(fn (int $failureCount): string => trans_choice('{1} :count address is still assigned to a device and was not deleted.|[2,*] :count addresses are still assigned to devices and were not deleted.', $failureCount, ['count' => $failureCount]));
    }

    /**
     * Creates an address from the form data and links the selected device (create page and subnet page).
     *
     * @param  array<string, mixed>  $data
     */
    public static function createRecord(array $data): IpAddress
    {
        Gate::authorize('viewAny', Subnet::class);
        Gate::authorize('view', Subnet::query()->findOrFail($data['subnet_id']));
        $assetId = Arr::pull($data, 'asset_id');

        return DB::transaction(function () use ($data, $assetId): IpAddress {
            $record = new IpAddress($data);
            $record->save();
            if (filled($assetId)) {
                $record->linkAsset($assetId);
            }

            return $record;
        });
    }

    /**
     * Saves the form data of an address and links the selected device (edit page and subnet page).
     *
     * @param  array<string, mixed>  $data
     */
    public static function updateRecord(IpAddress $record, array $data): IpAddress
    {
        if (isset($data['subnet_id']) && (string) $record->subnet_id !== (string) $data['subnet_id']) {
            Gate::authorize('viewAny', Subnet::class);
            Gate::authorize('view', Subnet::query()->findOrFail($data['subnet_id']));
        }
        $assetId = Arr::pull($data, 'asset_id');

        return DB::transaction(function () use ($record, $data, $assetId): IpAddress {
            $record->update($data);
            if (filled($assetId)) {
                $record->linkAsset($assetId);
            }

            return $record;
        });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListIpAddresses::route('/'), 'create' => CreateIpAddress::route('/create'),
            'view' => ViewIpAddress::route('/{record}'), 'edit' => EditIpAddress::route('/{record}/edit'),
        ];
    }

    private static function assetUrl(IpAddress $record): ?string
    {
        return $record->asset !== null && Gate::allows('view', $record->asset) ? AssetResource::getUrl('view', ['record' => $record->asset]) : null;
    }

    private static function assetLabel(Asset $asset): string
    {
        return $asset->name.' · '.$asset->asset_tag;
    }

    /** @return array<int|string, string> */
    private static function assetOptions(Get $get, ?IpAddress $record, ?string $search = null): array
    {
        if (! Gate::allows('viewAny', Asset::class)) {
            return [];
        }
        $subnet = static::selectedSubnet($get) ?? $record?->subnet;

        return Asset::query()
            ->where(fn (Builder $assets): Builder => $assets->whereNull('ip_address_id')->when($record !== null, fn (Builder $query): Builder => $query->orWhere('ip_address_id', $record->getKey())))
            ->when($search !== null && $search !== '', fn (Builder $assets): Builder => $assets->where(fn (Builder $query): Builder => $query
                ->where('name', 'like', '%'.$search.'%')->orWhere('asset_tag', 'like', '%'.$search.'%')))
            ->orderBy('name')->limit(50)->get()
            ->filter(fn (Asset $asset): bool => ($subnet === null || $subnet->allowsDeviceType($asset->category)) && Gate::allows('view', $asset))
            ->mapWithKeys(fn (Asset $asset): array => [$asset->getKey() => static::assetLabel($asset)])->all();
    }

    private static function subnetOptions(): array
    {
        if (! Gate::allows('viewAny', Subnet::class)) {
            return [];
        }

        return Subnet::query()->orderBy('name')->orderBy('cidr')->get(['id', 'name', 'cidr'])
            ->filter(fn (Subnet $subnet): bool => Gate::allows('view', $subnet))
            ->mapWithKeys(fn (Subnet $subnet): array => [$subnet->getKey() => $subnet->name.' ('.$subnet->cidr.')'])->all();
    }

    private static function selectedSubnet(Get $get): ?Subnet
    {
        if (! Gate::allows('viewAny', Subnet::class) || filter_var($get('subnet_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            return null;
        }
        $subnet = Subnet::query()->find($get('subnet_id'));

        return $subnet !== null && Gate::allows('view', $subnet) ? $subnet : null;
    }

    private static function updateAddressSuggestion(Get $get, Set $set, string $operation): void
    {
        if ($operation !== 'create') {
            return;
        }
        $type = $get('allocation_type');
        $subnet = static::selectedSubnet($get);
        $set('address', $subnet !== null && is_string($type) && isset(IpAddress::ALLOCATION_TYPES[$type]) ? $subnet->nextAvailableAddress($type) : null);
    }

    private static function addressSuggestionMessage(Get $get, string $operation): string
    {
        if ($operation !== 'create') {
            return __('The address stays unchanged when the subnet or allocation type changes. With configured ranges it must match the selected allocation type. IPv4 network and broadcast addresses are blocked up to /30.');
        }
        $subnet = static::selectedSubnet($get);
        $type = $get('allocation_type');
        if ($subnet === null || ! is_string($type) || ! isset(IpAddress::ALLOCATION_TYPES[$type])) {
            return __('Select a subnet and allocation type to suggest a free IP address.');
        }
        if (empty($subnet->allocation_ranges)) {
            return __('No allocation ranges configured. Please enter a usable IP address in the subnet manually.');
        }
        if (collect($subnet->allocation_ranges)->whereIn('type', IpAllocation::rangeTypes($type))->isEmpty()) {
            return __('No allocation range is configured for :type. Please create a matching range in the subnet first.', ['type' => __(IpAddress::ALLOCATION_TYPES[$type])]);
        }
        if ($subnet->nextAvailableAddress($type) === null) {
            return __('All IP addresses of the matching allocation ranges are already recorded. Please check the ranges or the recorded addresses.');
        }

        return __('The lowest IP address not yet recorded is suggested. Manual entry within a matching range is possible. The suggestion is not a reservation and only considers this management, not DHCP leases or network scans.');
    }
}
