<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\AssetImportAction;
use App\Filament\Imports\AssetImporter;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\TableExport;
use App\Models\Asset;
use App\Models\DeviceType;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class ListAssets extends ListRecords
{
    use HasPageHeader;

    protected static string $resource = AssetResource::class;

    /**
     * One tab per device type with its icon and number of devices; types without devices are left out.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = AssetResource::getEloquentQuery()->toBase()->reorder()->selectRaw('category, count(*) as aggregate')->groupBy('category')->pluck('aggregate', 'category');
        $tabs = ['all' => Tab::make(__('All devices'))->badge((int) $counts->sum())];
        foreach (DeviceType::query()->orderBy('name')->get() as $type) {
            if (($counts[$type->code] ?? 0) > 0) {
                $tabs['type-'.$type->code] = Tab::make($type->name)->icon($type->iconName())->badge((int) $counts[$type->code])
                    ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('category', $type->code));
            }
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            TableExport::make('inventar'),
            AssetImportAction::make()->label(__('Import CSV / XLSX'))
                ->importer(AssetImporter::class)->authorize(fn () => Gate::allows('import', Asset::class)),
        ];
    }
}
