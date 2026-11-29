<?php

namespace App\Filament;

use Livewire\Component;
use RomanSulzhyk\FilamentImport\Actions\ExcelImportAction;
use RomanSulzhyk\FilamentImport\Importing\ImportResult;
use RomanSulzhyk\FilamentImport\Importing\RowFailure;
use RomanSulzhyk\FilamentImport\Reading\SpreadsheetReader;

class AssetImportAction extends ExcelImportAction
{
    /** @var list<string> */
    protected array $sensitiveHeaders = [];

    /** @param array<string, mixed> $data */
    protected function runImport(array $data, Component $livewire): void
    {
        $this->sensitiveHeaders = [];
        $reader = $this->readerFor($data['file'] ?? null);
        foreach ($this->getImportColumns() as $column) {
            if (! $column->isSensitive()) {
                continue;
            }
            $mappedHeader = $data['columnMap'][$column->getName()] ?? null;
            foreach ($reader?->headers() ?? [] as $header) {
                if ($header === $mappedHeader || in_array(mb_strtolower($header), $column->getGuesses(), true)) {
                    $this->sensitiveHeaders[] = $header;
                }
            }
        }

        parent::runImport($data, $livewire);
    }

    protected function notifyCompleted(SpreadsheetReader $reader, ImportResult $result): void
    {
        foreach ($result->failures as $index => $failure) {
            $data = $failure->data;
            foreach ($this->sensitiveHeaders as $header) {
                if (array_key_exists($header, $data)) {
                    $data[$header] = __('[protected]');
                }
            }
            $result->failures[$index] = new RowFailure($failure->row, $data, $failure->messages);
        }

        parent::notifyCompleted($reader, $result);
    }
}
