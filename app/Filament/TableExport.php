<?php

namespace App\Filament;

use App\LocalDate;
use App\Locales;
use App\Services\Audit\AuditTrail;
use Carbon\CarbonInterface;
use Closure;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\Column;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/** CSV export (semicolon, UTF-8 with BOM) of the currently filtered and sorted list view for Excel. */
class TableExport
{
    public static function make(string $basename): Action
    {
        return Action::make('exportCsv')->label(__('Export'))->icon('heroicon-o-arrow-down-tray')->color('gray')
            ->authorize(fn (ListRecords $livewire): bool => Gate::allows('viewAny', $livewire::getResource()::getModel()))
            ->action(fn (ListRecords $livewire): StreamedResponse => self::download($livewire, $basename));
    }

    /**
     * @param  list<string>  $headings
     * @param  Closure(): iterable<list<mixed>>  $rows
     */
    public static function stream(string $basename, array $headings, Closure $rows): StreamedResponse
    {
        AuditTrail::record('export.csv', 'Data exported: '.$basename, ['category' => 'export', 'severity' => 'notice', 'properties' => ['file' => $basename, 'columns' => $headings]]);

        return response()->streamDownload(function () use ($headings, $rows): void {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, array_map(self::cell(...), $headings), ';');
            foreach ($rows() as $row) {
                fputcsv($handle, array_map(self::cell(...), $row), ';');
            }
            fclose($handle);
        }, $basename.'-'.LocalDate::today()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private static function download(ListRecords $livewire, string $basename): StreamedResponse
    {
        $columns = array_values(array_filter($livewire->getTable()->getVisibleColumns(), fn (Column $column): bool => ! $column->isHidden()));
        $query = $livewire->getFilteredSortedTableQuery();
        abort_if($query === null, 404);

        return self::stream($basename, array_map(fn (Column $column): string => strip_tags((string) $column->getLabel()), $columns), function () use ($query, $columns): iterable {
            foreach ($query->lazy(200) as $record) {
                yield array_map(fn (Column $column): mixed => self::value($column, $record), $columns);
            }
        });
    }

    private static function value(Column $column, Model $record): mixed
    {
        $column = (clone $column)->record($record);
        $state = $column->getState();
        $values = [];
        foreach (is_array($state) || $state instanceof Collection ? $state : [$state] as $item) {
            $formatted = method_exists($column, 'formatState') ? $column->formatState($item) : $item;
            $values[] = match (true) {
                $formatted instanceof CarbonInterface => $formatted->format(Locales::dateFormat()),
                is_bool($formatted) => $formatted ? __('Yes') : __('No'),
                $formatted instanceof UnitEnum => $formatted->name,
                $formatted instanceof Htmlable => strip_tags($formatted->toHtml()),
                default => $formatted,
            };
        }

        return implode(', ', array_filter($values, fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /** Prevents spreadsheets from evaluating cells as formulas. */
    private static function cell(mixed $value): string
    {
        $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5);

        return $text !== '' && ! is_numeric($text) && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }
}
