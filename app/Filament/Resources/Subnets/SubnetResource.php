<?php

namespace App\Filament\Resources\Subnets;

use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsForms;
use App\Filament\Resources\Subnets\Pages\CreateSubnet;
use App\Filament\Resources\Subnets\Pages\EditSubnet;
use App\Filament\Resources\Subnets\Pages\ListSubnets;
use App\Filament\Resources\Subnets\Pages\ViewSubnet;
use App\Filament\Resources\Subnets\RelationManagers\IpAddressesRelationManager;
use App\IpAllocation;
use App\IpNetwork;
use App\Locales;
use App\Models\DeviceType;
use App\Models\Subnet;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnitEnum;

class SubnetResource extends Resource
{
    protected static ?string $model = Subnet::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'IP Address Management';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'cidr', 'vlan_name', 'interface'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            'CIDR' => $record->cidr,
            __('VLAN') => $record->vlan_id === null ? null : trim($record->vlan_id.' '.$record->vlan_name),
        ]);
    }

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('Subnet');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Subnets');
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Subnet'))->description(__('Set the network address and permitted device types.'))->schema([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                TextInput::make('cidr')->label('CIDR')->required()->maxLength(64)
                    ->hintAction(OperationsForms::help(__('IPv4 or IPv6, e.g. 192.0.2.0/24 or 2001:db8::/64. Host bits are normalised to the network address.')))->helperText(__('The CIDR is locked for subnets that are in use.'))
                    ->disabled(fn (?Subnet $record): bool => $record?->ipAddresses()->exists() ?? false),
                TextInput::make('location')->label(__('Location'))->maxLength(255),
                Select::make('device_type_codes')->label(__('Device types'))->multiple()->searchable()->preload()
                    ->options(fn (): array => DeviceType::options())
                    ->hintAction(OperationsForms::help(__('These device types may use IP addresses from this subnet. Without a selection the subnet is available to all device types.'))),
            ]),
            FormLayout::section(__('Connection'))->description(__('How addresses are assigned and where the subnet is attached.'))->schema([
                Select::make('assignment')->label(__('IP assignment'))->options(Locales::labels(Subnet::ASSIGNMENTS))->placeholder(__('Not set')),
                TextInput::make('port')->label(__('Port'))->maxLength(64)->placeholder(__('e.g. bond0 or eth2')),
                TextInput::make('interface')->label(__('Interface'))->maxLength(64)->placeholder(__('e.g. SERVER')),
                TextInput::make('vlan_id')->label(__('VLAN ID'))->integer()->minValue(1)->maxValue(4094),
                TextInput::make('vlan_name')->label(__('VLAN name'))->maxLength(255)->columnSpanFull(),
            ])->columns(['default' => 1, 'md' => 2]),
            FormLayout::section(__('IP allocation ranges'))->description(__('Static and dynamic address ranges within the subnet.'))->afterHeader([OperationsForms::help(__('Several separate ranges are possible. Use full IPv4/IPv6 addresses; in IPv4 subnets from /24 to /32 also e.g. .1 to .50. Ranges must not overlap. Without ranges, IP addresses can still be created manually.'))->label(__('Help on IP allocation ranges'))])->schema([
                Repeater::make('allocation_ranges')->label(__('IP allocation ranges'))->hiddenLabel()->schema([
                    Select::make('type')->label(__('Allocation type'))->options(Locales::labels(IpAllocation::TYPES))->required(),
                    TextInput::make('start')->label(__('Start address'))->required()->maxLength(64),
                    TextInput::make('end')->label(__('End address'))->required()->maxLength(64),
                ])->columns(['default' => 1, 'lg' => 3])->defaultItems(0)->reorderable(false)->addActionLabel(__('Add range'))->columnSpanFull(),
            ])->columns(1),
            FormLayout::section(__('Description'))->description(__('Free text on the purpose and use of the subnet.'))->schema([
                Textarea::make('description')->label(__('Description'))->rows(2)->maxLength(10000)->columnSpanFull(),
            ])->collapsible()->collapsed(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::cardsOnTop($schema, cards: [
            DetailLayout::keyValues(__('Subnet'), 'heroicon-o-globe-alt', [
                TextEntry::make('name')->label(__('Name')),
                TextEntry::make('cidr')->label('CIDR')->copyable()->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('family')->label(__('IP version'))->formatStateUsing(fn (int $state): string => 'IPv'.$state),
                TextEntry::make('location')->label(__('Location'))->placeholder('—'),
                TextEntry::make('device_type_codes')->label(__('Device types'))->badge()->color('gray')
                    ->formatStateUsing(fn (string $state): string => DeviceType::query()->where('code', $state)->value('name') ?? $state)
                    ->placeholder(__('All device types')),
                TextEntry::make('address_count')->label(__('Recorded IP addresses'))->state(fn (Subnet $record): int => $record->ipAddresses()->count()),
                TextEntry::make('description')->label(__('Description'))->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Address range'), 'heroicon-o-calculator', [
                TextEntry::make('details.mask')->label(__('Subnet mask'))->state(fn (Subnet $record): string => IpNetwork::details($record->cidr)['mask'])->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('details.range')->label(__('Usable addresses'))->state(fn (Subnet $record): string => ($details = IpNetwork::details($record->cidr))['first'].' – '.$details['last'])->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('details.network')->label(__('Network address'))->state(fn (Subnet $record): string => IpNetwork::details($record->cidr)['network'])->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('details.broadcast')->label(__('Broadcast address'))->state(fn (Subnet $record): ?string => IpNetwork::details($record->cidr)['broadcast'])->placeholder('—')->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('details.hosts')->label(__('Host addresses'))->state(fn (Subnet $record): string => IpNetwork::details($record->cidr)['hosts']),
            ]),
            DetailLayout::keyValues(__('Connection'), 'heroicon-o-arrows-right-left', [
                TextEntry::make('assignment')->label(__('IP assignment'))->formatStateUsing(fn (string $state): string => __(Subnet::ASSIGNMENTS[$state] ?? $state))->placeholder('—'),
                TextEntry::make('port')->label(__('Port'))->placeholder('—')->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('interface')->label(__('Interface'))->placeholder('—'),
                TextEntry::make('vlan_id')->label(__('VLAN ID'))->placeholder('—'),
                TextEntry::make('vlan_name')->label(__('VLAN name'))->placeholder('—'),
            ]),
        ], main: [
            RepeatableEntry::make('allocation_ranges')->label(__('IP allocation ranges'))->table([
                TableColumn::make(__('Allocation type')), TableColumn::make(__('Start address')), TableColumn::make(__('End address')),
            ])->schema([
                TextEntry::make('type')->badge()->color('gray')->formatStateUsing(fn (string $state): string => __(IpAllocation::TYPES[$state])),
                TextEntry::make('start')->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('end')->extraAttributes(['class' => 'ifv-mono']),
            ])->placeholder(__('No allocation ranges configured')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            TextColumn::make('name')->label(__('Name'))->wrap()->searchable()->sortable(),
            TextColumn::make('cidr')->label('CIDR')->extraCellAttributes(['class' => 'ifv-mono'])->searchable(query: function (Builder $query, string $search): Builder {
                try {
                    $search = IpNetwork::subnet($search)['cidr'];
                } catch (InvalidArgumentException) {
                }

                return $query->where('cidr', 'like', '%'.$search.'%');
            })->sortable()->toggleable(),
            TextColumn::make('family')->label(__('IP version'))->formatStateUsing(fn (int $state): string => 'IPv'.$state)->badge()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('location')->label(__('Location'))->placeholder('—')->wrap()->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('vlan_id')->label(__('VLAN ID'))->placeholder('—')->sortable()->searchable()->toggleable(),
            TextColumn::make('vlan_name')->label(__('VLAN name'))->placeholder('—')->wrap()->searchable()->toggleable(),
            TextColumn::make('assignment')->label(__('IP assignment'))->formatStateUsing(fn (string $state): string => __(Subnet::ASSIGNMENTS[$state] ?? $state))->placeholder('—')->badge()->color('gray')->toggleable(),
            TextColumn::make('interface')->label(__('Interface'))->placeholder('—')->searchable()->sortable()->toggleable(),
            TextColumn::make('port')->label(__('Port'))->placeholder('—')->extraCellAttributes(['class' => 'ifv-mono'])->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('mask')->label(__('Subnet mask'))->state(fn (Subnet $record): string => IpNetwork::details($record->cidr)['mask'])->extraCellAttributes(['class' => 'ifv-mono'])->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('broadcast')->label(__('Broadcast address'))->state(fn (Subnet $record): ?string => IpNetwork::details($record->cidr)['broadcast'])->placeholder('—')->extraCellAttributes(['class' => 'ifv-mono'])->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('ip_addresses_count')->label(__('Recorded IPs'))->counts('ipAddresses')->sortable()->toggleable(),
            TextColumn::make('allocation_ranges')->label(__('IP allocation ranges'))->state(fn (Subnet $record): string => IpAllocation::describe($record->allocation_ranges))
                ->wrap()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('family')->label(__('IP version'))->options([4 => 'IPv4', 6 => 'IPv6']),
            SelectFilter::make('assignment')->label(__('IP assignment'))->options(Locales::labels(Subnet::ASSIGNMENTS)),
        ])->recordActions([
            ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                ->label(__('Actions'))->button()->color('gray'),
        ])
            ->emptyStateHeading(__('No subnets yet'))->emptyStateDescription(__('Create a subnet, then add or import individual IP addresses.'));
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record) && ! $record->ipAddresses()->exists();
    }

    public static function getRelations(): array
    {
        return [IpAddressesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubnets::route('/'), 'create' => CreateSubnet::route('/create'),
            'view' => ViewSubnet::route('/{record}'), 'edit' => EditSubnet::route('/{record}/edit'),
        ];
    }
}
