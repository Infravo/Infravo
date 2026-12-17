<?php

namespace App\Services\Advisories;

use App\ApplicationSettings;
use App\Models\SecurityAdvisory;
use App\Modules;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class AdvisoryFeed
{
    public const string FEED_URL = 'https://wid.cert-bund.de/content/public/securityAdvisory/rss';

    public const string API_URL = 'https://wid.cert-bund.de/content/public/securityAdvisory';

    public const string PORTAL_URL = 'https://wid.cert-bund.de/portal/wid/securityadvisory';

    public const int BACKFILL_DAYS = 90;

    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 40;

    public static function isEnabled(): bool
    {
        return (bool) app(ApplicationSettings::class)->values()['advisory_check_enabled'] && Modules::enabled('software');
    }

    /** Reads the RSS feed as a trigger and loads new or updated advisories with CVEs and products from the WID API. */
    public function sync(): int
    {
        $feed = $this->feed();
        $backfill = ! SecurityAdvisory::query()->exists();
        $known = SecurityAdvisory::whereIn('wid', array_keys($feed))->pluck('published_at', 'wid');
        $pending = array_keys(array_filter($feed, fn (Carbon $date, string $wid): bool => ! $known->has($wid) || $known[$wid]->lt($date), ARRAY_FILTER_USE_BOTH));
        if ($pending === [] && ! $backfill) {
            return 0;
        }
        $cutoff = now()->subDays(self::BACKFILL_DAYS);
        $changed = 0;
        for ($page = 0; $page < ($backfill ? self::MAX_PAGES : 5); $page++) {
            $rows = $this->page($page);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $advisory = $this->store($row);
                if ($advisory !== null) {
                    $changed++;
                    $pending = array_values(array_diff($pending, [$advisory->wid]));
                }
            }
            $oldest = Carbon::parse(end($rows)['published'] ?? 'now');
            if ($backfill ? $oldest->lt($cutoff) : $pending === []) {
                break;
            }
        }

        return $changed;
    }

    /** @return array<string, Carbon> */
    private function feed(): array
    {
        $xml = @simplexml_load_string($this->request(self::FEED_URL), options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || ! isset($xml->channel->item)) {
            throw new RuntimeException('The BSI feed did not return valid RSS.');
        }
        $items = [];
        foreach ($xml->channel->item as $item) {
            parse_str((string) parse_url((string) $item->link, PHP_URL_QUERY), $query);
            $wid = $query['name'] ?? null;
            if (! is_string($wid) || preg_match('/^WID-SEC-\d{4}-\d{4,}$/', $wid) !== 1) {
                continue;
            }
            try {
                $items[$wid] = Carbon::parse((string) $item->pubDate)->setTimezone(config('app.timezone'));
            } catch (Throwable) {
                continue;
            }
        }

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function page(int $page): array
    {
        $body = json_decode($this->request(self::API_URL, ['size' => self::PAGE_SIZE, 'page' => $page, 'sort' => 'published,desc']), true);
        if (! is_array($body) || ! isset($body['content']) || ! is_array($body['content']) || ! array_is_list($body['content'])) {
            throw new RuntimeException('The BSI API did not return a valid advisory list.');
        }

        return array_values(array_filter($body['content'], 'is_array'));
    }

    /** @param array<string, mixed> $row */
    private function store(array $row): ?SecurityAdvisory
    {
        $wid = $row['name'] ?? null;
        $title = $row['title'] ?? null;
        if (! is_string($wid) || preg_match('/^WID-SEC-\d{4}-\d{4,}$/', $wid) !== 1 || ! is_string($title) || ! is_string($row['published'] ?? null)) {
            return null;
        }
        try {
            $published = Carbon::parse($row['published'])->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
        $advisory = SecurityAdvisory::where('wid', $wid)->first() ?? new SecurityAdvisory;
        $advisory->forceFill([
            'wid' => $wid,
            'external_id' => is_string($row['uuid'] ?? null) && preg_match('/^[0-9a-f-]{36}$/i', $row['uuid']) === 1 ? $row['uuid'] : null,
            'title' => mb_substr(trim($title), 0, 500),
            'classification' => is_string($row['classification'] ?? null) ? mb_substr($row['classification'], 0, 20) : null,
            'base_score' => is_int($row['basescore'] ?? null) ? max(0, min(100, $row['basescore'])) : null,
            'status' => is_string($row['status'] ?? null) ? mb_substr($row['status'], 0, 20) : null,
            'no_patch' => (bool) ($row['noPatch'] ?? false),
            'cves' => $this->strings($row['cves'] ?? [], '/^CVE-\d{4}-\d{4,}$/'),
            'product_names' => $this->strings($row['productNames'] ?? []),
            'published_at' => $published,
            'url' => self::PORTAL_URL.'?name='.$wid,
        ])->save();

        return $advisory;
    }

    /** @return list<string> */
    private function strings(mixed $values, ?string $pattern = null): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_slice(array_values(array_unique(array_filter(array_map(fn (mixed $value): ?string => is_string($value) && trim($value) !== ''
            && ($pattern === null || preg_match($pattern, trim($value)) === 1) ? mb_substr(trim($value), 0, 255) : null, $values)))), 0, 500);
    }

    /** @param array<string, mixed> $query */
    private function request(string $url, array $query = []): string
    {
        try {
            $response = $this->http()->get($url, $query);
        } catch (ConnectionException) {
            throw new RuntimeException('The BSI warning and information service is currently unreachable.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('The BSI warning and information service returned HTTP '.$response->status().'.');
        }

        return $response->body();
    }

    private function http(): PendingRequest
    {
        return Http::connectTimeout(10)->timeout(40)->withOptions(['allow_redirects' => false]);
    }
}
