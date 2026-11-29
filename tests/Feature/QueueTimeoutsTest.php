<?php

namespace Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use Tests\TestCase;

class QueueTimeoutsTest extends TestCase
{
    public function test_every_job_finishes_before_the_queue_would_hand_it_out_again(): void
    {
        $retryAfter = config('queue.connections.redis.retry_after');
        $checked = 0;

        foreach (File::files(app_path('Jobs')) as $file) {
            $class = new ReflectionClass('App\\Jobs\\'.$file->getFilenameWithoutExtension());
            if (! $class->implementsInterface(ShouldQueue::class) || ! $class->hasProperty('timeout')) {
                continue;
            }
            $timeout = $class->getProperty('timeout')->getDefaultValue();
            $this->assertLessThan($retryAfter, $timeout, $class->getShortName().' must not run longer than retry_after.');
            $checked++;
        }

        $this->assertGreaterThan(0, $checked);
    }
}
