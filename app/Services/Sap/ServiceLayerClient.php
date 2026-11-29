<?php

namespace App\Services\Sap;

use App\Exceptions\SapException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ServiceLayerClient
{
    public static function enabled(): bool
    {
        return config('procurement.sap.enabled') === true && collect(['base_url', 'company_db', 'username', 'password'])->every(fn (string $key): bool => filled(config('procurement.sap.'.$key)))
            && preg_match('~^https://[^/?#]+/b1s/v[12]/?$~', (string) config('procurement.sap.base_url')) === 1;
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query);
    }

    public function post(string $path, array $payload): array
    {
        return $this->send('POST', $path, $payload);
    }

    private function key(): string
    {
        return 'procurement:sap-session:'.hash('sha256', json_encode(collect(config('procurement.sap'))->only(['base_url', 'company_db', 'username', 'password'])->all()));
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->asJson()->connectTimeout(10)->timeout(config('procurement.sap.timeout', 30))
            ->withOptions(['verify' => config('procurement.sap.ca_bundle') ?: true, 'allow_redirects' => false]);
    }

    private function send(string $method, string $path, array $data): array
    {
        if (! self::enabled()) {
            throw new SapException('The SAP connection is disabled or not fully configured.');
        }
        if (preg_match('~^[A-Za-z]+(?:\(\d+\))?$~', $path) !== 1) {
            throw new SapException('Invalid SAP endpoint.');
        }
        $base = rtrim(config('procurement.sap.base_url'), '/').'/';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $cookies = Cache::remember($this->key(), now()->addMinutes(20), function () use ($base): array {
                $login = $this->http()->post($base.'Login', ['CompanyDB' => config('procurement.sap.company_db'), 'UserName' => config('procurement.sap.username'), 'Password' => config('procurement.sap.password')]);
                if (! $login->successful() || ! is_string($login->json('SessionId'))) {
                    throw new SapException('SAP sign-in failed.', $login->status());
                }
                $cookies = ['B1SESSION' => $login->json('SessionId')];
                foreach ($login->cookies()->toArray() as $cookie) {
                    if ($cookie['Name'] === 'ROUTEID') {
                        $cookies['ROUTEID'] = $cookie['Value'];
                    }
                }

                return $cookies;
            });
            $response = $this->http()->withCookies($cookies, parse_url($base, PHP_URL_HOST))->send($method, $base.$path, [$method === 'GET' ? 'query' : 'json' => $data]);
            if ($response->status() === 401 && $attempt === 0) {
                Cache::forget($this->key());

                continue;
            }
            if (! $response->successful()) {
                throw new SapException('SAP request failed (HTTP '.$response->status().').', $response->status());
            }
            $result = $response->json();
            if (! is_array($result)) {
                throw new SapException('Invalid SAP response.');
            }

            return $result;
        }
        throw new SapException('SAP session could not be renewed.');
    }

    /** @return array<int, array<string, mixed>> */
    public function all(string $entity, array $query = []): array
    {
        $rows = [];
        $skip = 0;
        for ($page = 0; $page < 500; $page++) {
            $result = $this->get($entity, $query + ['$orderby' => 'DocEntry', '$top' => 100, '$skip' => $skip]);
            if (! isset($result['value']) || ! is_array($result['value'])) {
                throw new SapException('Incomplete SAP list query.');
            }
            $rows = array_merge($rows, $result['value']);
            if (! isset($result['@odata.nextLink']) && ! isset($result['odata.nextLink'])) {
                return $rows;
            }
            if ($result['value'] === []) {
                throw new SapException('Invalid SAP paging.');
            }
            $skip += count($result['value']);
        }
        throw new SapException('SAP query exceeds the safe page limit.');
    }
}
