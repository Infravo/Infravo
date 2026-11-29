<?php

namespace App\Filament\Resources\Vulnerabilities\Pages;

use App\Filament\Resources\Vulnerabilities\VulnerabilityResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListVulnerabilities extends ListRecords
{
    protected static string $resource = VulnerabilityResource::class;

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('All')),
            'exploited' => Tab::make(__('Actively exploited'))->icon('heroicon-o-fire')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('kev', true)),
            'affecting' => Tab::make(__('Affects us'))->icon('heroicon-o-shield-exclamation')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas('matches', fn (Builder $matches) => $matches->whereIn('status', ['open', 'affected']))),
            'critical' => Tab::make(__('Critical'))
                ->modifyQueryUsing(fn (Builder $query): Builder => VulnerabilityResource::whereClassification($query, 'kritisch')),
        ];
    }
}
