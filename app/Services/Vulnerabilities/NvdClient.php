<?php

namespace App\Services\Vulnerabilities;

use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

/**
 * Fetches CVEs page by page from the NVD API 2.0 and respects its rate limit:
 * 5 requests per 30 seconds without a key, 50 with a key. A time window may span at most 120 days.
 */
class NvdClient
{
    public const string URL = 'https://services.nvd.nist.gov/rest/json/cves/2.0';

    public const int PAGE_SIZE = 2000;

    public const int MAX_WINDOW_DAYS = 120;

    private const string SOURCE = 'The NVD API';

    private bool $requested = false;

    public function __construct(private ExternalJson $http, private ?string $apiKey = null) {}

    public function withApiKey(?string $apiKey): static
    {
        return new static($this->http, filled($apiKey) ? $apiKey : null);
    }

    /** @param callable(list<array<mixed>>): void $page */
    public function published(Carbon $from, Carbon $to, callable $page): int
    {
        return $this->windows('pubStartDate', 'pubEndDate', $from, $to, $page);
    }

    /** @param callable(list<array<mixed>>): void $page */
    public function modified(Carbon $from, Carbon $to, callable $page): int
    {
        return $this->windows('lastModStartDate', 'lastModEndDate', $from, $to, $page);
    }

    /**
     * All CVEs from the KEV catalog, regardless of the publication date.
     *
     * @param  callable(list<array<mixed>>): void  $page
     */
    public function exploited(callable $page): int
    {
        return $this->pages(['hasKev' => ''], $page);
    }

    /** @param callable(list<array<mixed>>): void $page */
    private function windows(string $startKey, string $endKey, Carbon $from, Carbon $to, callable $page): int
    {
        $count = 0;
        $start = $from->copy()->utc();
        $to = $to->copy()->utc();
        while ($start->lt($to)) {
            $end = $start->copy()->addDays(self::MAX_WINDOW_DAYS)->min($to);
            $count += $this->pages([$startKey => self::format($start), $endKey => self::format($end)], $page);
            $start = $end;
        }

        return $count;
    }

    /**
     * @param  array<string, string>  $query
     * @param  callable(list<array<mixed>>): void  $page
     */
    private function pages(array $query, callable $page): int
    {
        $count = 0;
        $index = 0;
        do {
            $body = $this->request([...$query, 'resultsPerPage' => self::PAGE_SIZE, 'startIndex' => $index]);
            $items = is_array($body['vulnerabilities'] ?? null) ? $body['vulnerabilities'] : [];
            $cves = array_values(array_filter(array_map(fn (mixed $item): mixed => is_array($item) ? ($item['cve'] ?? null) : null, $items), 'is_array'));
            if ($cves !== []) {
                $page($cves);
            }
            $count += count($cves);
            $index += self::PAGE_SIZE;
            $total = is_int($body['totalResults'] ?? null) ? $body['totalResults'] : 0;
        } while ($items !== [] && $index < $total);

        return $count;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<mixed>
     */
    private function request(array $query): array
    {
        $headers = $this->apiKey === null ? [] : ['apiKey' => $this->apiKey];
        $this->pause();
        $response = $this->http->response(self::URL, $query, self::SOURCE, $headers, 90);
        if (in_array($response->status(), [403, 429, 503], true)) {
            Sleep::for(30)->seconds();
            $response = $this->http->response(self::URL, $query, self::SOURCE, $headers, 90);
        }

        return ExternalJson::json($response, self::SOURCE);
    }

    private function pause(): void
    {
        if ($this->requested) {
            Sleep::for($this->apiKey === null ? 6000 : 700)->milliseconds();
        }
        $this->requested = true;
    }

    private static function format(Carbon $date): string
    {
        return $date->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
