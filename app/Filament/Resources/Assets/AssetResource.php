<?php

namespace App\Filament\Resources\Assets;

use App\DomainAccess;
use App\Eur;
use App\Filament\DetailLayout;
use App\Filament\FormLayout;
use App\Filament\OperationsAttachmentActions;
use App\Filament\OperationsForms;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Assets\RelationManagers\ContractsRelationManager;
use App\Filament\Resources\Assets\RelationManagers\HandoversRelationManager;
use App\Filament\Resources\Assets\RelationManagers\SoftwareRelationManager;
use App\Filament\Resources\Assets\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Assets\RelationManagers\TicketsRelationManager;
use App\Filament\Resources\Assets\RelationManagers\VulnerabilitiesRelationManager;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\IntuneCompliance;
use App\LocalDate;
use App\Locales;
use App\Models\Asset;
use App\Models\DeviceType;
use App\Models\IntuneDevice;
use App\Models\IpAddress;
use App\Models\Supplier;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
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
use Filament\Schemas\Components\View;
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

class AssetResource extends Resource
{
    protected static ?string $model = Asset::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = 'Management';

    protected static ?string $recordTitleAttribute = 'name';

    /** @return list<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'asset_tag', 'serial_number', 'network_name', 'mac_address_lan', 'mac_address_wlan', 'mac_address_dock', 'ipAddress.address'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return array_filter([
            __('Asset tag') => $record->asset_tag,
            __('IP address') => $record->ipAddress?->address,
        ]);
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with(['ipAddress']);
    }

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('Device');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Devices');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['assignedUser', 'deviceType', 'intuneDevice']);
    }

    public static function form(Schema $schema): Schema
    {
        return FormLayout::make($schema, main: [
            FormLayout::section(__('Device'))->schema([
                TextInput::make('asset_tag')->label(__('Asset tag'))->required()->maxLength(80)->unique(ignoreRecord: true),
                TextInput::make('name')->label(__('Device name'))->required()->maxLength(255),
                Select::make('category')->label(__('Device type'))->options(fn (): array => DeviceType::options())->searchable()->preload()
                    ->required()->default(fn (): ?string => DeviceType::defaultCode())->live()
                    ->afterStateUpdated(function (Get $get, Set $set, ?Asset $record): void {
                        if (filled($get('ip_address_id')) && ! static::availableIpAddresses(IpAddress::query(), $get('category'), $record)->whereKey($get('ip_address_id'))->exists()) {
                            $set('ip_address_id', null);
                        }
                    }),
                TextInput::make('manufacturer')->label(__('Manufacturer'))->maxLength(255),
                TextInput::make('model')->label(__('Model'))->maxLength(255),
                TextInput::make('serial_number')->label(__('Serial number'))->maxLength(255),
            ]),
            FormLayout::section(__('Network'))->schema([
                TextInput::make('network_name')->label(__('Network name'))->hintAction(OperationsForms::help(__('Host name of the device, independent of the device name.')))->maxLength(255),
                OperationsForms::related('ip_address_id', __('Primary IP address'), 'ipAddress', IpAddress::class, 'address')
                    ->relationship('ipAddress', 'address', modifyQueryUsing: fn (Builder $query, Get $get, ?Asset $record): Builder => static::availableIpAddresses($query, $get('category'), $record))
                    ->getOptionLabelFromRecordUsing(fn (IpAddress $record): string => $record->address.' · '.$record->subnet->name)
                    ->hintAction(OperationsForms::help(__('Only unassigned IP addresses from matching subnets. Subnets without a type restriction are open to all device types.'))),
                TextInput::make('mac_address_lan')->label(__('LAN MAC address'))->rules(['nullable', 'mac_address'])->maxLength(17),
                TextInput::make('mac_address_wlan')->label(__('Wi-Fi MAC address'))->rules(['nullable', 'mac_address'])->maxLength(17),
                TextInput::make('mac_address_dock')->label(__('Dock MAC address'))->rules(['nullable', 'mac_address'])->maxLength(17),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Scope of delivery and license'))->schema([
                Textarea::make('included_accessories')->label(__('Included accessories'))->helperText(__('For example a power supply or docking station.'))->rows(2)->maxLength(10000)->columnSpanFull(),
                TextInput::make('windows_product_key')->label(__('Windows product key'))->password()->revealable()->autocomplete('new-password')
                    ->maxLength(29)->regex(Asset::PRODUCT_KEY_PATTERN)
                    ->formatStateUsing(fn (): ?string => null)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->helperText(fn (?Asset $record): string => $record?->windows_product_key
                        ? __('A key is stored. Leave empty to keep it. It can be shown on the detail page.')
                        : __('Optional, in the format XXXXX-XXXXX-XXXXX-XXXXX-XXXXX. Stored encrypted.'))
                    ->columnSpanFull(),
            ])->columns(['default' => 1, 'md' => 2])->columnSpanFull(),
            FormLayout::section(__('Notes'))->schema([
                Textarea::make('note')->label(__('Note'))->rows(3)->maxLength(10000)->columnSpanFull(),
            ]),
        ], aside: [
            FormLayout::section(__('Assignment'))->schema([
                Select::make('status')->label(__('Status'))->options(Locales::labels(Asset::STATUSES))->required()->default('in_use')
                    ->helperText(fn (?Asset $record): ?string => $record?->intuneDevice !== null ? __('Set by the Intune sync: “Out of sync” after :days days without a check-in, “In use” again after the next one.', ['days' => IntuneCompliance::STALE_DAYS]) : null),
                TextInput::make('location')->label(__('Location'))->maxLength(255),
                OperationsForms::users('assigned_user_id', __('Assigned employee'))->options(fn (?Asset $record): array => OperationsForms::userOptions(User::orderBy('name')->pluck('name', 'id')->all(), $record?->assigned_user_id))
                    ->live()->afterStateUpdated(fn (Set $set) => $set('assigned_to', null)),
                TextInput::make('assigned_to')->label(__('Responsible (free text)'))->maxLength(255)->disabled(fn (Get $get): bool => filled($get('assigned_user_id')))
                    ->hintAction(OperationsForms::help(__('Keeps existing free-text and Intune details when no user is assigned.'))),
                TextInput::make('department')->label(__('Department / Organization'))->maxLength(255),
            ])->columns(1),
            FormLayout::section(__('Purchase and support'))->schema([
                OperationsForms::supplier(),
                OperationsForms::date('purchased_on')->label(__('Purchase date')),
                OperationsForms::money('purchase_cost_eur', __('Purchase cost'), false),
                OperationsForms::date('warranty_until')->label(__('Warranty until')),
                OperationsForms::date('support_until')->label(__('Support until')),
            ])->columns(1),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DetailLayout::make($schema, main: [
            Section::make(__('Intune script jobs'))->icon('heroicon-o-command-line')
                ->visible(fn (Asset $record): bool => $record->intuneScriptExecutions()->exists())
                ->schema([View::make('filament.components.intune-script-executions')]),
            Section::make('Microsoft Intune')->icon('heroicon-o-computer-desktop')
                ->description(__('Information supplied by the device sync. Inventory data is maintained separately.'))
                ->visible(fn (Asset $record): bool => $record->intuneDevice !== null)->schema([
                    TextEntry::make('intuneDevice.data.deviceName')->label(__('Intune device name'))->placeholder('—'),
                    TextEntry::make('intuneDevice.data.operatingSystem')->label(__('Operating system'))->placeholder('—'),
                    TextEntry::make('intuneDevice.data.osVersion')->label(__('Version'))->placeholder('—'),
                    TextEntry::make('intuneDevice.data.manufacturer')->label(__('Manufacturer'))->placeholder('—'),
                    TextEntry::make('intuneDevice.data.model')->label(__('Model'))->placeholder('—'),
                    TextEntry::make('intuneDevice.data.userPrincipalName')->label(__('Primary user'))->placeholder('—'),
                    TextEntry::make('intuneDevice.data.complianceState')->label(__('Compliance'))->badge()->placeholder('—'),
                    TextEntry::make('intuneDevice.data.isEncrypted')->label(__('Encryption'))->formatStateUsing(fn ($state): string => $state === null ? __('Unknown') : ($state ? __('Encrypted') : __('Not encrypted'))),
                    TextEntry::make('intuneDevice.data.lastSyncDateTime')->label(__('Last device check-in'))->dateTime()->placeholder('—'),
                    TextEntry::make('intuneDevice.synced_at')->label(__('Infravo sync'))->dateTime(),
                    TextEntry::make('intuneDevice.is_present')->label(__('Included in the last sync'))->formatStateUsing(fn ($state): string => $state ? __('Yes') : __('No · check the assignment')),
                    TextEntry::make('intuneDevice.managed_device_id')->label(__('Intune device ID'))->copyable(),
                ])->columns(['default' => 1, 'sm' => 2, 'lg' => 3]),
            Section::make(__('Network'))->icon('heroicon-o-globe-alt')->schema([
                TextEntry::make('network_name')->label(__('Network name'))->placeholder('—'),
                TextEntry::make('ipAddress.address')->label(__('Primary IP address'))->placeholder('—')->extraAttributes(['class' => 'ifv-mono'])->visible(fn () => DomainAccess::canRead(IpAddress::class))
                    ->url(fn (Asset $record) => $record->ipAddress ? IpAddressResource::getUrl('view', ['record' => $record->ipAddress]) : null),
                TextEntry::make('mac_address_lan')->label(__('LAN MAC address'))->placeholder('—')->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('mac_address_wlan')->label(__('Wi-Fi MAC address'))->placeholder('—')->extraAttributes(['class' => 'ifv-mono']),
                TextEntry::make('mac_address_dock')->label(__('Dock MAC address'))->placeholder('—')->extraAttributes(['class' => 'ifv-mono']),
            ])->columns(['default' => 1, 'sm' => 2, 'lg' => 3]),
            Section::make(__('Scope of delivery and license'))->icon('heroicon-o-key')->schema([
                TextEntry::make('included_accessories')->label(__('Included accessories'))->placeholder('—')->columnSpanFull(),
                TextEntry::make('windows_product_key')->label(__('Windows product key'))->extraAttributes(['class' => 'ifv-mono'])
                    ->state(fn (Asset $record): string => $record->windows_product_key ? '•••••-•••••-•••••-•••••-•••••' : __('Not stored'))
                    ->suffixAction(Action::make('showWindowsProductKey')->label(__('Show product key'))->icon(Heroicon::OutlinedEye)
                        ->authorize(fn (Asset $record): bool => Gate::allows('view', $record))
                        ->visible(fn (Asset $record): bool => filled($record->windows_product_key))
                        ->modalHeading(__('Windows product key'))->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
                        ->schema([TextInput::make('key')->label(__('Windows product key'))->password()->revealable()->readOnly()->dehydrated(false)])
                        ->fillForm(fn (Asset $record): array => ['key' => $record->windows_product_key]))
                    ->columnSpanFull(),
            ]),
            Section::make(__('Documents'))->icon('heroicon-o-paper-clip')->schema([
                OperationsAttachmentActions::entry(),
            ]),
            Section::make(__('Notes'))->icon('heroicon-o-pencil-square')->schema([
                TextEntry::make('note')->label(__('Note'))->hiddenLabel()->placeholder('—'),
            ]),
        ], aside: [
            DetailLayout::keyValues(__('Device'), 'heroicon-o-computer-desktop', [
                TextEntry::make('asset_tag')->label(__('Asset tag'))->copyable(),
                TextEntry::make('creation_source')->label(__('Origin'))->formatStateUsing(fn (string $state): string => __(Asset::CREATION_SOURCES[$state]))->badge()
                    ->color(fn (string $state): string => in_array($state, ['intune', 'procurement', 'workflow'], true) ? 'info' : 'gray'),
                TextEntry::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(Asset::STATUSES[$state]))->badge()->color(fn (string $state): string => self::statusColor($state)),
                TextEntry::make('name')->label(__('Device name')),
                TextEntry::make('deviceType.name')->label(__('Device type')),
                TextEntry::make('manufacturer')->label(__('Manufacturer'))->placeholder('—'), TextEntry::make('model')->label(__('Model'))->placeholder('—'),
                TextEntry::make('serial_number')->label(__('Serial number'))->placeholder('—')->extraAttributes(['class' => 'ifv-mono']),
            ]),
            DetailLayout::keyValues(__('Assignment'), 'heroicon-o-user', [
                TextEntry::make('assigned_to')->label(__('Responsible'))->state(fn (Asset $record): ?string => $record->assignedUser?->name ?? $record->assigned_to)->placeholder('—'),
                TextEntry::make('department')->label(__('Department'))->placeholder('—'),
                TextEntry::make('location')->label(__('Location'))->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Purchase and support'), 'heroicon-o-banknotes', [
                TextEntry::make('purchase_cost_cents')->label(__('Purchase cost'))->formatStateUsing(fn ($state) => Eur::format((int) $state))->placeholder('—'),
                TextEntry::make('supplier.name')->label(__('Supplier'))->placeholder('—')
                    ->visible(fn (): bool => DomainAccess::canRead(Supplier::class))
                    ->url(fn ($record): ?string => $record->supplier !== null && Gate::allows('view', $record->supplier)
                        ? SupplierResource::getUrl('view', ['record' => $record->supplier]) : null),
                TextEntry::make('purchased_on')->label(__('Purchase date'))->date()->placeholder('—'),
                TextEntry::make('warranty_until')->label(__('Warranty until'))->date()->placeholder('—'),
                TextEntry::make('support_until')->label(__('Support until'))->date()->placeholder('—'),
            ]),
            DetailLayout::keyValues(__('Procurement'), 'heroicon-o-shopping-cart', [
                TextEntry::make('procurementItem.request.number')->label(__('Procurement request'))
                    ->url(fn (Asset $record): ?string => $record->procurementItem === null ? null : ProcurementRequestResource::getUrl('view', ['record' => $record->procurementItem->request])),
            ])->visible(fn (Asset $record): bool => $record->procurementItem !== null && Gate::allows('view', $record->procurementItem->request)),
        ]);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'in_use' => 'success',
            'out_of_sync' => 'danger',
            default => 'primary',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('asset_tag')->columns([
            TextColumn::make('asset_tag')->label(__('Asset tag'))->searchable()->sortable(),
            TextColumn::make('name')->label(__('Device name'))->searchable()->sortable()->description(fn (Asset $record) => trim(($record->manufacturer ?? '').' '.($record->model ?? ''))),
            TextColumn::make('assigned_to')->label(__('Responsible'))->state(fn (Asset $record): ?string => $record->assignedUser?->name ?? $record->assigned_to)
                ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $names): Builder => $names
                    ->where('assigned_to', 'like', '%'.$search.'%')->orWhereHas('assignedUser', fn (Builder $users): Builder => $users->where('name', 'like', '%'.$search.'%'))))->toggleable(),
            TextColumn::make('deviceType.name')->label(__('Device type'))->icon(fn (Asset $record): ?string => $record->deviceType?->iconName())->sortable(),
            TextColumn::make('creation_source')->label(__('Origin'))->formatStateUsing(fn (string $state): string => __(Asset::CREATION_SOURCES[$state]))->badge()->sortable()->toggleable()
                ->color(fn (string $state): string => in_array($state, ['intune', 'procurement', 'workflow'], true) ? 'info' : 'gray')
                ->tooltip(fn (string $state): ?string => $state === 'legacy' ? __('Older entry without a clearly traceable source.') : null),
            TextColumn::make('status')->label(__('Status'))->formatStateUsing(fn ($state): string => __(Asset::STATUSES[$state]))->badge()->sortable()
                ->color(fn (string $state): string => self::statusColor($state))
                ->tooltip(fn (Asset $record): ?string => $record->status === 'out_of_sync' ? __('No check-in with Intune for more than :days days.', ['days' => IntuneCompliance::STALE_DAYS]) : null),
            TextColumn::make('last_seen')->label(__('Last seen'))->state(fn (Asset $record): ?Carbon => $record->lastSeenAt())->dateTime()->placeholder('—')
                ->tooltip(__('Last check-in of the device with Intune.'))->toggleable()
                ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(IntuneDevice::query()->select('data->lastSyncDateTime')
                    ->whereColumn('intune_devices.asset_id', 'assets.id')->limit(1), $direction === 'desc' ? 'desc' : 'asc')),
            TextColumn::make('location')->label(__('Location'))->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('serial_number')->label(__('Serial number'))->searchable()->toggleable(isToggledHiddenByDefault: true)->extraCellAttributes(['class' => 'ifv-mono']),
            TextColumn::make('department')->label(__('Department'))->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('network_name')->label(__('Network name'))->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('mac_address_lan')->label(__('LAN MAC address'))->searchable()->toggleable(isToggledHiddenByDefault: true)->extraCellAttributes(['class' => 'ifv-mono']),
            TextColumn::make('mac_address_wlan')->label(__('Wi-Fi MAC address'))->searchable()->toggleable(isToggledHiddenByDefault: true)->extraCellAttributes(['class' => 'ifv-mono']),
            TextColumn::make('mac_address_dock')->label(__('Dock MAC address'))->searchable()->toggleable(isToggledHiddenByDefault: true)->extraCellAttributes(['class' => 'ifv-mono']),
            TextColumn::make('support_until')->label(__('Support until'))->date()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ])->filters([
            SelectFilter::make('creation_source')->label(__('Origin'))->options(Locales::labels(Asset::CREATION_SOURCES)),
            SelectFilter::make('status')->label(__('Status'))->options(Locales::labels(Asset::STATUSES)),
            SelectFilter::make('intune_state')->label(__('Intune issue'))->options([...Locales::labels(IntuneCompliance::CHECKS), 'no_intune' => __('Client without Intune')])
                ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereIn('assets.id', IntuneCompliance::assetIds($data['value'])) : $query),
            Filter::make('expired_support')->label(__('Support expired'))->query(fn (Builder $query) => $query->where('support_until', '<', LocalDate::today()->toDateString())),
        ])
            ->recordActions([
                ActionGroup::make([ViewAction::make(), EditAction::make(), DeleteAction::make()])
                    ->label(__('Actions'))->button()->color('gray'),
            ])
            ->emptyStateHeading(__('No inventory devices yet'))->emptyStateDescription(__('Create a first entry.'));
    }

    private static function availableIpAddresses(Builder $query, mixed $category, ?Asset $record): Builder
    {
        if (! is_string($category) || $category === '') {
            return $query->whereRaw('1 = 0');
        }

        return $query->with('subnet')->orderBy('ip_addresses.address_sort')->whereHas('subnet', fn (Builder $subnets): Builder => $subnets->forDeviceType($category))
            ->whereNotIn('ip_addresses.id', Asset::query()->select('ip_address_id')->whereNotNull('ip_address_id')
                ->when($record !== null, fn (Builder $assets): Builder => $assets->whereKeyNot($record->getKey())));
    }

    public static function getRelations(): array
    {
        return [
            ContractsRelationManager::class,
            TicketsRelationManager::class,
            TasksRelationManager::class,
            SoftwareRelationManager::class,
            VulnerabilitiesRelationManager::class,
            HandoversRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListAssets::route('/'), 'create' => CreateAsset::route('/create'), 'view' => ViewAsset::route('/{record}'), 'edit' => EditAsset::route('/{record}/edit')];
    }
}
