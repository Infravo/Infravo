<?php

namespace App\Services\Outline;

use App\ApplicationSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Read access to a self-hosted Outline knowledge base (an API token with read permission is enough). */
class OutlineClient
{
    public const int MIN_QUERY_LENGTH = 4;

    private const int CACHE_SECONDS = 300;

    public function __construct(private ApplicationSettings $settings) {}

    public static function enabled(): bool
    {
        $settings = app(ApplicationSettings::class);

        return (bool) $settings->values()['outline_enabled'] && filled($settings->values()['outline_url']) && filled($settings->secret('outline_api_token'));
    }

    /**
     * Searches articles. On errors the list stays empty so that forms never fail because of the knowledge base.
     *
     * @return list<array{title:string, url:string, context:string}>
     */
    public function suggestions(string $query, ?string $collectionId = null, int $limit = 5): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        if (! self::enabled() || mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return [];
        }
        try {
            return Cache::remember('outline:search:'.sha1($this->baseUrl().'|'.$collectionId.'|'.$limit.'|'.mb_strtolower($query)), self::CACHE_SECONDS, fn (): array => $this->search($query, $collectionId, $limit));
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }

    /** @return list<array{title:string, url:string, context:string}> */
    public function search(string $query, ?string $collectionId, int $limit): array
    {
        $body = $this->post('/api/documents.search', array_filter(['query' => mb_substr($query, 0, 200), 'limit' => max(1, min(10, $limit)), 'collectionId' => $collectionId]));
        $results = [];
        foreach (is_array($body['data'] ?? null) ? $body['data'] : [] as $row) {
            $document = is_array($row) && is_array($row['document'] ?? null) ? $row['document'] : null;
            if ($document === null || ! is_string($document['title'] ?? null) || ! is_string($document['id'] ?? null)) {
                continue;
            }
            $path = is_string($document['url'] ?? null) && str_starts_with($document['url'], '/doc/') ? $document['url'] : '/doc/'.rawurlencode($document['id']);
            $results[] = ['title' => Str::limit(strip_tags($document['title']), 120), 'url' => $this->baseUrl().$path, 'context' => $this->clean((string) ($row['context'] ?? ''))];
        }

        return $results;
    }

    public function test(): string
    {
        $info = $this->post('/api/auth.info');
        $name = $info['data']['user']['name'] ?? null;
        $team = $info['data']['team']['name'] ?? null;
        if (! is_string($name)) {
            throw ValidationException::withMessages(['outline' => __('Outline did not return a valid response. Check the address and token.')]);
        }
        $collections = $this->post('/api/collections.list', ['limit' => 100]);
        $count = is_array($collections['data'] ?? null) ? count($collections['data']) : 0;

        return is_string($team)
            ? __('Connected as :name (:team). Visible collections: :count.', ['name' => $name, 'team' => $team, 'count' => $count])
            : __('Connected as :name. Visible collections: :count.', ['name' => $name, 'count' => $count]);
    }

    private function baseUrl(): string
    {
        return rtrim((string) $this->settings->values()['outline_url'], '/');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload = []): array
    {
        if (blank($this->baseUrl()) || blank($this->settings->secret('outline_api_token'))) {
            throw ValidationException::withMessages(['outline' => __('The knowledge base is not yet fully configured.')]);
        }
        try {
            $response = $this->http()->post($this->baseUrl().$path, $payload);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['outline' => __('Outline is currently unreachable.')]);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw ValidationException::withMessages(['outline' => __('Outline request failed (HTTP :status). Check the address, token and permissions.', ['status' => $response->status()])]);
        }

        return $response->json();
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) $this->settings->secret('outline_api_token'))->acceptJson()->asJson()->connectTimeout(5)->timeout(10)->withOptions(['allow_redirects' => false]);
    }

    private function clean(string $text): string
    {
        return Str::limit(trim(preg_replace('/\s+/u', ' ', str_replace(['**', '__', '`'], '', strip_tags($text))) ?? ''), 180);
    }
}
