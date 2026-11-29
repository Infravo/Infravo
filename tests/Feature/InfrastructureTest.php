<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

class InfrastructureTest extends TestCase
{
    #[Group('infrastructure')]
    public function test_redis_cache_and_the_running_queue_worker(): void
    {
        if (getenv('INFRAVO_INFRASTRUCTURE_TESTS') !== '1') {
            $this->markTestSkipped('Requires the running Docker Redis service and queue worker.');
        }

        $key = 'infravo-probe-'.Str::uuid();
        $cache = Cache::store('redis');

        try {
            $cache->put($key, 'cached', 60);
            $this->assertSame('cached', $cache->get($key));

            dispatch(function () use ($key): void {
                Cache::store('redis')->put($key, 'processed', 60);
            })->onConnection('redis');

            $deadline = microtime(true) + 15;

            while ($cache->get($key) !== 'processed' && microtime(true) < $deadline) {
                usleep(100000);
            }

            $this->assertSame('processed', $cache->get($key));
        } finally {
            $cache->forget($key);
        }
    }
}
