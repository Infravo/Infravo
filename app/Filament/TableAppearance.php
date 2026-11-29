<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Tables\Table;

class TableAppearance
{
    public static function register(): void
    {
        Table::configureUsing(function (Table $table): void {
            $table->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()->label(__('Filter'))->color('gray')->outlined()->size('sm')
                ->extraAttributes(['class' => 'infravo-table-filter-trigger'], merge: true));
        });
    }
}
