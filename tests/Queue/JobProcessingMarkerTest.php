<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Cache\Repository;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Queue\JobProcessingMarker;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class JobProcessingMarkerTest extends TestCase
{
    #[TestWith([true])]
    #[TestWith([false])]
    public function testFailedDeletionCanBeRetriedEvenIfTheMarkerIsAbsent(bool $present): void
    {
        $store = new class extends WorkerArrayStore {
            public bool $failDeletion = true;

            public function forget(string $key): bool
            {
                return $this->failDeletion ? false : parent::forget($key);
            }
        };
        $cache = new Repository($store, ['store' => 'markers']);
        if ($present) {
            $cache->put('job-processing:uuid', true, 60);
        }
        $marker = new JobProcessingMarker($cache, 'job-processing:uuid');

        try {
            $marker->clear();
            $this->fail('Failed deletion must prevent the handoff.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Cache store [markers] rejected forget().', $exception->getMessage());
        }

        $this->assertSame($present, $cache->has('job-processing:uuid'));
        $store->failDeletion = false;
        $marker->clear();
        $this->assertFalse($cache->has('job-processing:uuid'));
    }
}
