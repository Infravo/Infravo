<?php

namespace App\Filament\Resources\SoftwareProducts\Pages;

use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Filament\TableExport;
use App\Locales;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListSoftwareProducts extends ListRecords
{
    protected static string $resource = SoftwareProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            TableExport::make('software'),
            Action::make('exportInstallations')->label(__('Export installations'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->authorize(fn (): bool => Gate::allows('viewAny', SoftwareProduct::class))
                ->action(fn (): StreamedResponse => TableExport::stream('software-installations', [__('Software'), __('Manufacturer'), __('Version'), __('Device'), __('Source'), __('Last seen')], function (): iterable {
                    foreach (SoftwareInstallation::query()->with(['product', 'asset', 'intuneDevice.asset'])->orderBy('software_product_id')->orderBy('version')->lazyById(200) as $installation) {
                        yield [$installation->product->name, $installation->product->vendor, $installation->version,
                            $installation->asset?->name ?? $installation->intuneDevice?->asset?->name ?? ($installation->intuneDevice?->data['deviceName'] ?? null),
                            __(SoftwareProduct::SOURCES[$installation->source] ?? $installation->source), $installation->last_seen_at?->timezone(config('infravo.timezone'))->format(Locales::dateTimeFormat())];
                    }
                })),
        ];
    }
}
