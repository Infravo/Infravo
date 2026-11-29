<?php

namespace App\Filament\Imports;

use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\Gate;

abstract class OperationsImporter extends Importer
{
    protected function beforeSave(): void
    {
        $gate = Gate::forUser($this->import->user);
        $gate->authorize('import', static::$model);
        $gate->authorize($this->record->exists ? 'update' : 'create', $this->record->exists ? $this->record : static::$model);
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return __('Import completed: :count rows processed successfully.', ['count' => $import->successful_rows]);
    }
}
