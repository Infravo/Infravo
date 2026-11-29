<?php

namespace App;

use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;

/** Compares valid license seats with the recorded installations per software (calculated once per request). */
class LicenseBalances
{
    /** @var array<int, array{licenses:int, seats:?int, installed:int, difference:?int, status:string}>|null */
    private ?array $balances = null;

    /** @return array{licenses:int, seats:?int, installed:int, difference:?int, status:string}|null */
    public function for(int $productId): ?array
    {
        return $this->all()[$productId] ?? null;
    }

    /** @return list<int> */
    public function productIds(string $status): array
    {
        return array_keys(array_filter($this->all(), fn (array $balance): bool => $balance['status'] === $status));
    }

    /** @return array<int, array{licenses:int, seats:?int, installed:int, difference:?int, status:string}> */
    private function all(): array
    {
        if ($this->balances !== null) {
            return $this->balances;
        }
        $installed = SoftwareInstallation::query()
            ->selectRaw('software_product_id, count(distinct intune_device_id) as devices, sum(case when intune_device_id is null then 1 else 0 end) as manual')
            ->groupBy('software_product_id')->get()->mapWithKeys(fn ($row): array => [(int) $row->software_product_id => (int) $row->devices + (int) $row->manual]);
        $required = SoftwareProduct::query()->whereNotNull('required_seats')->pluck('required_seats', 'id')->map(fn ($seats): int => (int) $seats);
        $balances = [];
        foreach ($required as $id => $seats) {
            $balances[$id] = ['licenses' => 0, 'seats' => 0];
        }
        foreach (SoftwareLicense::query()->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', LocalDate::today()->toDateString()))->get(['software_product_id', 'seats']) as $license) {
            $id = (int) $license->software_product_id;
            $current = $balances[$id] ?? ['licenses' => 0, 'seats' => 0];
            $balances[$id] = ['licenses' => $current['licenses'] + 1, 'seats' => $current['seats'] === null || $license->seats === null ? null : $current['seats'] + $license->seats];
        }

        return $this->balances = collect($balances)->map(function (array $balance, int $id) use ($installed, $required): array {
            $count = (int) ($installed[$id] ?? 0);
            $needed = max($count, $required[$id] ?? 0);
            $difference = $balance['seats'] === null ? null : $balance['seats'] - $needed;

            return [...$balance, 'installed' => $count, 'difference' => $difference,
                'status' => $difference === null || $difference === 0 ? 'ok' : ($difference < 0 ? 'short' : 'unused')];
        })->all();
    }
}
