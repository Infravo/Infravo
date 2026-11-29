<?php

namespace App\Filament\Resources\BudgetLines\Pages;

use App\Filament\Imports\BudgetLineImporter;
use App\Filament\Resources\BudgetLines\BudgetLineResource;
use App\Models\BudgetLine;
use Asignua\FilamentSpreadsheetGrid\Concerns\InteractsWithSpreadsheetGrid;
use Asignua\FilamentSpreadsheetGrid\SpreadsheetGrid;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;
use RomanSulzhyk\FilamentImport\Actions\ExcelImportAction;

class ListBudgetLines extends ListRecords
{
    use HasPageHeader;
    use InteractsWithSpreadsheetGrid;

    protected static string $resource = BudgetLineResource::class;

    protected function spreadsheetGrid(SpreadsheetGrid $grid): SpreadsheetGrid
    {
        return $grid->toggleable(default: false, persist: false)->autosave(false, toggle: false)->atomic();
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            ExcelImportAction::make()->label(__('Import CSV / XLSX'))
                ->importer(BudgetLineImporter::class)->authorize(fn () => Gate::allows('import', BudgetLine::class)),
        ];
    }
}
