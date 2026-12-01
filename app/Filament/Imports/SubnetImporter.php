<?php

namespace App\Filament\Imports;

use App\IpNetwork;
use App\Models\Subnet;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Imports subnets from network lists. Existing subnets (same CIDR) are updated. Mask, address range, network and
 * broadcast address are derived from the CIDR, so such columns in the file are not needed. Rows without a subnet,
 * e.g. a WAN line without its own network, are skipped.
 */
class SubnetImporter extends Importer
{
    protected static ?string $model = Subnet::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('cidr')->label(__('Subnet (CIDR)'))->requiredMapping()
                ->guess(['cidr', 'subnet', 'ip subnet', 'ip subnetz', 'ip-subnetz', 'subnetz', 'netz', 'network', 'netzwerk', 'ip network', 'ip-netz'])
                ->exampleHeader(__('Subnet (CIDR)'))->example('192.168.10.0/24')
                ->fillRecordUsing(fn (): null => null),
            ImportColumn::make('subnet_mask')->label(__('Subnet mask'))
                ->guess(['subnet mask', 'subnetmask', 'subnetmaske', 'subnet-maske', 'netmask', 'netzmaske', 'mask', 'maske'])
                ->example('255.255.255.0')->fillRecordUsing(fn (): null => null),
            ImportColumn::make('name')->label(__('Name'))->ignoreBlankState()
                ->guess(['name', 'netzname', 'bezeichnung', 'beschreibung', 'subnet name'])->example(__('Server LAN'))
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('description')->label(__('Description'))
                ->guess(['description', 'notiz', 'notizen', 'bemerkung', 'bemerkungen', 'kommentar', 'comment', 'note'])
                ->rules(['nullable', 'string', 'max:10000']),
            ImportColumn::make('location')->label(__('Location'))->guess(['location', 'standort', 'ort', 'site'])
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('assignment')->label(__('IP assignment'))
                ->guess(['ip adresszuweisung', 'ip-adresszuweisung', 'adresszuweisung', 'zuweisung', 'ip assignment', 'assignment', 'address assignment', 'vergabe'])
                ->example('DHCP')
                ->castStateUsing(fn (mixed $state): ?string => self::assignment($state)),
            ImportColumn::make('port')->label(__('Port'))->guess(['port', 'firewall port'])->example('bond0')
                ->rules(['nullable', 'string', 'max:64']),
            ImportColumn::make('interface')->label(__('Interface'))->guess(['interface', 'schnittstelle'])->example('SERVER')
                ->rules(['nullable', 'string', 'max:64']),
            ImportColumn::make('vlan_id')->label(__('VLAN ID'))->guess(['vlan', 'vlan id', 'vlan-id', 'vlan nr', 'vlan-nr', 'vlan nummer', 'vlan number'])->example('1001')
                ->castStateUsing(fn (mixed $state): mixed => self::vlan($state)),
            ImportColumn::make('vlan_name')->label(__('VLAN name'))
                ->guess(['vlan beschreibung', 'vlan-beschreibung', 'vlan name', 'vlan-name', 'vlan bezeichnung', 'vlan description'])->example(__('Server VLAN'))
                ->rules(['nullable', 'string', 'max:255']),
        ];
    }

    public function resolveRecord(): ?Subnet
    {
        Gate::forUser($this->import->user)->authorize('import', Subnet::class);
        $cidr = $this->cidr();
        if ($cidr === null) {
            return null;
        }
        $this->data['cidr'] = $cidr;

        return Subnet::query()->where('cidr', $cidr)->lockForUpdate()->first() ?? new Subnet;
    }

    protected function beforeSave(): void
    {
        $this->record->cidr = $this->data['cidr'];
        if (blank($this->record->name)) {
            $this->record->name = $this->data['cidr'];
        }
        Gate::forUser($this->import->user)->authorize(
            $this->record->exists ? 'update' : 'create',
            $this->record->exists ? $this->record : Subnet::class,
        );
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return __('Import completed: :count rows processed successfully.', ['count' => $import->successful_rows]);
    }

    /** The subnet in CIDR notation; "192.168.10.0" with a separate mask column is accepted as well. */
    private function cidr(): ?string
    {
        $value = trim((string) ($this->data['cidr'] ?? ''));
        if ($value === '') {
            return null;
        }
        try {
            if (! str_contains($value, '/')) {
                $mask = trim((string) ($this->data['subnet_mask'] ?? ''));
                if ($mask === '') {
                    throw new InvalidArgumentException(__('The subnet :value has no prefix length. Use CIDR notation (e.g. 192.168.10.0/24) or map the subnet mask column.', ['value' => $value]));
                }
                $value .= '/'.IpNetwork::prefixFromMask($mask);
            }

            return IpNetwork::subnet($value)['cidr'];
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['cidr' => $exception->getMessage()]);
        }
    }

    /** "Static", "DHCP" and combinations such as "DHCP / Static" as written in network lists. */
    private static function assignment(mixed $state): ?string
    {
        $value = mb_strtolower(trim((string) $state));
        if ($value === '' || $value === '-') {
            return null;
        }
        $dhcp = str_contains($value, 'dhcp');
        $static = (bool) preg_match('/stati|fest|fix|manu/u', $value);

        return match (true) {
            $dhcp && $static => 'mixed',
            $dhcp => 'dhcp',
            $static => 'static',
            in_array($value, array_keys(Subnet::ASSIGNMENTS), true) => $value,
            default => throw ValidationException::withMessages(['assignment' => __('Unknown IP assignment ":value". Use Static, DHCP or DHCP and static.', ['value' => trim((string) $state)])]),
        };
    }

    /** "-" and empty cells mean no VLAN; "VLAN 10" is read as 10. */
    private static function vlan(mixed $state): mixed
    {
        $value = trim((string) $state);
        if ($value === '' || in_array($value, ['-', '–', '—'], true)) {
            return null;
        }

        return preg_match('/^(?:vlan\s*)?(\d+)(?:\.0+)?$/iD', $value, $match) === 1 ? (int) $match[1] : $value;
    }
}
