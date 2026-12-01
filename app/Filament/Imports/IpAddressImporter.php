<?php

namespace App\Filament\Imports;

use App\IpNetwork;
use App\Locales;
use App\Models\IpAddress;
use App\Models\Subnet;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class IpAddressImporter extends Importer
{
    protected static ?string $model = IpAddress::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('address')->label(__('IP address'))->requiredMapping()->rules(['required', 'string'])
                ->guess(['address', 'ip', 'ip-address', 'ip address', 'ip-adresse'])->exampleHeader(__('IP address'))->example('192.0.2.1')
                ->castStateUsing(function (mixed $state): string {
                    try {
                        return IpNetwork::address((string) $state);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['address' => $exception->getMessage()]);
                    }
                }),
            ImportColumn::make('status')->label(__('Status'))->ignoreBlankState()->example('available')
                ->castStateUsing(fn (mixed $state): string => match (mb_strtolower(trim((string) $state))) {
                    'verfügbar' => 'available', 'reserviert' => 'reserved', 'zugewiesen' => 'assigned',
                    default => mb_strtolower(trim((string) $state)),
                }),
            ImportColumn::make('allocation_type')->label(__('Allocation type'))->guess(['Vergabetyp', 'Vergabeart', 'allocation_type', 'allocation type', 'Typ', 'type'])
                ->ignoreBlankState()->rules(['nullable', Rule::in(array_keys(IpAddress::ALLOCATION_TYPES))])->example(__('Static'))
                ->castStateUsing(fn (mixed $state): string => match (mb_strtolower(trim((string) $state))) {
                    'statisch', 'static' => 'static', 'dhcp' => 'dhcp', 'dhcp fixed', 'dhcp_fixed', 'dhcp-fixed' => 'dhcp_fixed', default => trim((string) $state),
                }),
            ImportColumn::make('mac_address')->label(__('MAC address'))->guess(['MAC Adresse', 'MAC-Adresse', 'MAC address', 'mac_address'])
                ->rules(['nullable', 'mac_address'])->exampleHeader(__('MAC address'))->example('02:00:00:00:00:01')
                ->castStateUsing(fn (mixed $state): mixed => is_string($state) ? trim($state) : $state),
            ImportColumn::make('hostname')->label(__('Hostname'))->guess(['hostname', 'host name', 'host', 'rechnername', 'computername', 'dns name', 'dns-name', 'gerätename'])
                ->rules(['nullable', 'string', 'max:255'])->example('srv-backup01'),
            ImportColumn::make('function')->label(__('Function'))->guess(['funktion', 'function', 'verwendung', 'zweck', 'purpose', 'rolle', 'role'])
                ->rules(['nullable', 'string', 'max:500'])->example(__('Backup server')),
            ImportColumn::make('note')->label(__('Note'))->guess(['note', 'notiz', 'notizen', 'bemerkung', 'kommentar', 'comment', 'bezeichnung', 'beschreibung', 'description'])
                ->rules(['nullable', 'string', 'max:10000']),
        ];
    }

    /** @return array<Component> */
    public static function getOptionsFormComponents(): array
    {
        return [
            Toggle::make('skip_address_only')->label(__('Skip rows that only contain an IP address'))->default(true)
                ->helperText(__('Address lists often contain every address of a network; only rows with further values are imported.')),
            Select::make('default_allocation_type')->label(__('Allocation type for new addresses without one'))
                ->options(Locales::labels(IpAddress::ALLOCATION_TYPES))->default('static')->placeholder(__('Not set')),
        ];
    }

    private ?int $subnetId = null;

    /** @var list<array{id: int, cidr: string, prefix: int}>|null */
    private ?array $subnets = null;

    public function resolveRecord(): ?IpAddress
    {
        $gate = Gate::forUser($this->import->user);
        $gate->authorize('import', IpAddress::class);
        if (($this->options['skip_address_only'] ?? false) && $this->onlyAddress()) {
            return null;
        }
        $fixed = filled($this->options['subnet_id'] ?? null);
        $subnet = $fixed ? Subnet::query()->lockForUpdate()->find($this->options['subnet_id']) : $this->containingSubnet($this->data['address']);
        if ($subnet === null) {
            throw ValidationException::withMessages(['subnet_id' => $fixed
                ? __('Please select an existing subnet.')
                : __('No subnet contains :address. Create or import the subnet first.', ['address' => $this->data['address']])]);
        }
        $gate->authorize('view', $subnet);
        $this->subnetId = $subnet->getKey();

        return IpAddress::query()->where('subnet_id', $subnet->getKey())->where('address', $this->data['address'])
            ->first() ?? new IpAddress(['subnet_id' => $subnet->getKey()]);
    }

    protected function beforeSave(): void
    {
        $this->record->subnet_id = $this->subnetId;
        if (! $this->record->exists) {
            if (blank($this->record->allocation_type) && filled($this->options['default_allocation_type'] ?? null)) {
                $this->record->allocation_type = $this->options['default_allocation_type'];
            }
            if (blank($this->data['status'] ?? null) && collect(['hostname', 'function', 'mac_address'])->contains(fn (string $field): bool => filled($this->record->{$field}))) {
                $this->record->status = 'assigned';
            }
        }
        Gate::forUser($this->import->user)->authorize(
            $this->record->exists ? 'update' : 'create',
            $this->record->exists ? $this->record : IpAddress::class,
        );
    }

    /** Rows of a full address list that carry nothing but the address. */
    private function onlyAddress(): bool
    {
        $fields = array_diff(array_map(fn (ImportColumn $column): string => $column->getName(), static::getColumns()), ['address']);

        return collect($fields)->every(fn (string $field): bool => blank($this->data[$field] ?? null));
    }

    /** The most specific subnet that contains the address, so 10.1.2.3 lands in 10.1.2.0/24 rather than 10.0.0.0/8. */
    private function containingSubnet(string $address): ?Subnet
    {
        $this->subnets ??= Subnet::query()->orderBy('id')->get(['id', 'cidr'])
            ->map(fn (Subnet $subnet): array => ['id' => $subnet->getKey(), 'cidr' => $subnet->cidr, 'prefix' => (int) explode('/', $subnet->cidr)[1]])->all();
        $match = collect($this->subnets)->filter(fn (array $subnet): bool => IpNetwork::contains($subnet['cidr'], $address))->sortByDesc('prefix')->first();

        return $match === null ? null : Subnet::query()->lockForUpdate()->find($match['id']);
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return __('Import completed: :count rows processed successfully.', ['count' => $import->successful_rows]);
    }
}
