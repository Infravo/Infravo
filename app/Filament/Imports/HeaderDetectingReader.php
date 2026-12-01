<?php

namespace App\Filament\Imports;

use RomanSulzhyk\FilamentImport\Reading\HeaderRow;
use RomanSulzhyk\FilamentImport\Reading\SpreadsheetReader;

/**
 * Finds the real header row in sheets that start with a title or notes above the table, e.g.
 * "Internal IP networks" in A1 and the column names in row 3. The package takes the first non-empty row.
 *
 * Among the first rows, the header is the first one that has at least 60 % as many filled cells as the fullest of them
 * (and at least two). A normal sheet keeps its first row; a one-cell title above a wide table is skipped.
 */
final class HeaderDetectingReader implements SpreadsheetReader
{
    /** Rows after the first non-empty one that are considered as the header. */
    private const int LOOKAHEAD = 10;

    /** Rows after the chosen header used to keep unheaded columns that hold data. */
    private const int SAMPLE_ROWS = 200;

    /** @var list<string>|null */
    private ?array $headers = null;

    /** Line of the chosen header; null when the package's own header row is right. */
    private ?int $headerLine = null;

    public function __construct(private readonly SpreadsheetReader $reader) {}

    public function headers(): array
    {
        $this->detect();

        return $this->headers;
    }

    public function rows(): iterable
    {
        $this->detect();
        if ($this->headerLine === null) {
            yield from $this->reader->rows();

            return;
        }

        $count = count($this->headers);
        foreach ($this->reader->rows() as $line => $row) {
            if ($line <= $this->headerLine) {
                continue;
            }

            yield $line => array_combine($this->headers, array_pad(array_slice(array_values($row), 0, $count), $count, null));
        }
    }

    private function detect(): void
    {
        if ($this->headers !== null) {
            return;
        }

        $first = $this->reader->headers();
        /** @var list<array{int|null, list<mixed>}> $candidates */
        $candidates = [[null, array_map(fn (string $header): ?string => preg_match('/^column_\d+$/', $header) === 1 ? null : $header, $first)]];
        $rows = [];
        foreach ($this->reader->rows() as $line => $row) {
            $rows[] = [$line, array_values($row)];
            if (count($rows) >= self::LOOKAHEAD + self::SAMPLE_ROWS) {
                break;
            }
        }
        $candidates = [...$candidates, ...array_slice($rows, 0, self::LOOKAHEAD)];

        $filled = array_map(fn (array $candidate): int => count(array_filter($candidate[1], fn (mixed $value): bool => $value !== null && trim((string) $value) !== '')), $candidates);
        $needed = max(2, (int) ceil(max($filled) * 0.6));
        $chosen = 0;
        foreach ($filled as $index => $count) {
            if ($count >= $needed) {
                $chosen = $index;
                break;
            }
        }

        if ($chosen === 0) {
            $this->headers = $first;

            return;
        }

        [$this->headerLine, $values] = $candidates[$chosen];
        $sample = array_map(fn (array $row): array => $row[1], array_filter($rows, fn (array $row): bool => $row[0] > $this->headerLine));
        $this->headers = HeaderRow::clean($values, $sample);
    }
}
