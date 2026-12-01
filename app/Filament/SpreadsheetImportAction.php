<?php

namespace App\Filament;

use App\Filament\Imports\HeaderDetectingReader;
use RomanSulzhyk\FilamentImport\Actions\ExcelImportAction;
use RomanSulzhyk\FilamentImport\Reading\SpreadsheetReader;

/** The package's import action, but sheets may start with a title or notes above the table. */
class SpreadsheetImportAction extends ExcelImportAction
{
    /** @var array<int, HeaderDetectingReader> */
    private array $detectingReaders = [];

    protected function readerFor(mixed $state, bool $rethrow = false): ?SpreadsheetReader
    {
        $reader = parent::readerFor($state, $rethrow);

        return $reader === null ? null : $this->detectingReaders[spl_object_id($reader)] ??= new HeaderDetectingReader($reader);
    }
}
