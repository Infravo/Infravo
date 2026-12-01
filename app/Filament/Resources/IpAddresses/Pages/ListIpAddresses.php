<?php

namespace App\Filament\Resources\IpAddresses\Pages;

use App\Filament\Imports\IpAddressImporter;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Filament\SpreadsheetImportAction;
use App\Models\IpAddress;
use App\Models\Subnet;
use Asignua\FilamentSpreadsheetGrid\Concerns\InteractsWithSpreadsheetGrid;
use Asignua\FilamentSpreadsheetGrid\SpreadsheetGrid;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ListIpAddresses extends ListRecords
{
    use HasPageHeader;
    use InteractsWithSpreadsheetGrid;

    protected static string $resource = IpAddressResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        if (! $this->canReadSubnets()) {
            return [];
        }

        $tabs = ['all' => Tab::make(__('All subnets'))];

        foreach (Subnet::query()->orderBy('name')->orderBy('cidr')->get(['id', 'name', 'cidr']) as $subnet) {
            // Filament writes extra tab attributes without escaping them, so the tooltip is escaped here.
            $tabs['subnet-'.$subnet->getKey()] = Tab::make($subnet->name)
                ->extraAttributes(['title' => e($subnet->name.' ('.$subnet->cidr.')')])
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('subnet_id', $subnet->getKey()));
        }

        return $tabs;
    }

    public function getTabsContentComponent(): Component
    {
        $tabs = $this->getCachedTabs();
        $activeTabIndex = array_search($this->activeTab ?? array_key_first($tabs), array_keys($tabs), true);

        return Tabs::make(__('Subnets'))
            ->key('resourceTabs', isInheritable: false)
            ->tabs(collect($tabs)->map(fn (Tab $tab, string $key): Tab => Tab::make($tab->getLabel())
                ->extraAttributes($tab->getExtraAttributes())->key($key, isInheritable: false))->values()->all())
            ->activeTab($activeTabIndex === false ? 1 : $activeTabIndex + 1)
            ->extraAttributes([
                'class' => 'infravo-subnet-tabs',
                'x-init' => "\$watch('tab', value => \$wire.set('activeTab', value)); \$nextTick(() => \$el.querySelector('.fi-tabs-item.fi-active')?.scrollIntoView({ block: 'nearest', inline: 'nearest' }))",
            ], merge: true)
            ->hidden(empty($tabs));
    }

    protected function modifyQueryWithActiveTab(Builder $query, bool $isResolvingRecord = false): Builder
    {
        if (blank($this->activeTab) || $this->activeTab === 'all') {
            return $query;
        }

        if (! $this->canReadSubnets() || ! array_key_exists($this->activeTab, $this->getCachedTabs())) {
            return $query->whereRaw('1 = 0');
        }

        return parent::modifyQueryWithActiveTab($query, $isResolvingRecord);
    }

    private function canReadSubnets(): bool
    {
        return Gate::allows('viewAny', Subnet::class) && Gate::allows('view', new Subnet);
    }

    protected function spreadsheetGrid(SpreadsheetGrid $grid): SpreadsheetGrid
    {
        return $grid
            ->toggleable(default: false, persist: false)
            ->autosave(false, toggle: false)
            ->atomic();
    }

    protected function getHeaderActions(): array
    {
        return [
            SpreadsheetImportAction::make('importIpAddresses')->label(__('Import IP addresses'))->color('gray')
                ->modalHeading(__('Import IP addresses'))
                ->modalDescription(__('XLSX, CSV or TSV, at most 2,000 data rows and 10 MB. Map the columns of your file below; only the IP address is required. Each address goes to the most specific subnet that contains it, so import the subnets first. Existing addresses are updated.'))
                ->importer(IpAddressImporter::class)->syncRowLimit(2000)->maxFileSize(10240)
                ->authorize(fn (): bool => Gate::allows('import', IpAddress::class) && Gate::allows('viewAny', Subnet::class))
                ->beforeImport(function (): void {
                    Gate::authorize('import', IpAddress::class);
                    Gate::authorize('viewAny', Subnet::class);
                }),
            CreateAction::make(),
        ];
    }
}
