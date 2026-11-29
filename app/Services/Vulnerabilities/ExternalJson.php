<?php

namespace App\Services\Vulnerabilities;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Shared JSON fetching for the vulnerability sources: short timeouts, no redirects, readable error messages. */
class ExternalJson
{
    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     * @return array<mixed>
     */
    public function get(string $url, array $query, string $source, array $headers = [], int $timeout = 30): array
    {
        return $this->decode(fn (): Response => $this->http($headers, $timeout)->get($url, $query), $source);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    public function post(string $url, array $body, string $source, int $timeout = 60): array
    {
        return $this->decode(fn (): Response => $this->http([], $timeout)->post($url, $body), $source);
    }

    /**
     * Returns the response including its status so that callers can wait when rate limited.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    public function response(string $url, array $query, string $source, array $headers = [], int $timeout = 60): Response
    {
        try {
            return $this->http($headers, $timeout)->get($url, $query);
        } catch (ConnectionException) {
            throw new RuntimeException($source.' is currently unreachable.');
        }
    }

    /** @return array<mixed> */
    public static function json(Response $response, string $source): array
    {
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new RuntimeException($source.' returned HTTP '.$response->status().'.');
        }

        return $body;
    }

    /**
     * @param  callable(): Response  $request
     * @return array<mixed>
     */
    private function decode(callable $request, string $source): array
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new RuntimeException($source.' is currently unreachable.');
        }

        return self::json($response, $source);
    }

    /** @param array<string, string> $headers */
    private function http(array $headers, int $timeout): PendingRequest
    {
        return Http::acceptJson()->withHeaders($headers)->connectTimeout(10)->timeout($timeout)->withOptions(['allow_redirects' => false]);
    }
}
