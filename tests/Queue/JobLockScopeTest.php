<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\Queueable;
use Hypervel\Bus\UniqueLock;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Queue\Queue;
use Hypervel\Tests\TestCase;

class JobLockScopeTest extends TestCase
{
    public function testLockKeysPreserveLegacyBytesWithoutResolverAndApplyScopeWhenRegistered(): void
    {
        $job = new JobLockScopeTestJob;
        $middleware = new WithoutOverlapping('orders');
        $shared = (new WithoutOverlapping('orders'))->shared();
        $global = (new WithoutOverlapping('orders'))->globally();

        $this->assertSame(
            'laravel_unique_job:' . JobLockScopeTestJob::class . ':u-1',
            UniqueLock::getKey($job),
        );
        $this->assertSame(
            'laravel_debounced_job:' . JobLockScopeTestJob::class . ':d-1',
            DebounceLock::getKey($job),
        );
        $this->assertSame(
            'laravel-queue-overlap:' . JobLockScopeTestJob::class . ':orders',
            $middleware->getLockKey($job),
        );
        $this->assertSame(
            'laravel-queue-overlap:orders',
            $shared->getLockKey($job),
        );
        $this->assertSame(
            'laravel-queue-overlap:' . JobLockScopeTestJob::class . ':orders',
            $global->getLockKey($job),
        );

        Queue::resolveJobLockScopeUsing(static fn (object $candidate, ?string $connection): ?string => $connection === 'central'
            ? null
            : 'tenant-uuid-1');

        $this->assertSame(
            'laravel_unique_job:tenant-uuid-1:' . JobLockScopeTestJob::class . ':u-1',
            UniqueLock::getKey($job),
        );
        $this->assertSame(
            'laravel_unique_job:' . JobLockScopeTestJob::class . ':u-1',
            UniqueLock::getKeyForConnection($job, 'central'),
        );
        $this->assertSame(
            'laravel_debounced_job:tenant-uuid-1:' . JobLockScopeTestJob::class . ':d-1',
            DebounceLock::getKey($job),
        );
        $this->assertSame(
            'laravel_debounced_job:' . JobLockScopeTestJob::class . ':d-1',
            DebounceLock::getKeyForConnection($job, 'central'),
        );
        $this->assertSame(
            'laravel-queue-overlap:tenant-uuid-1:' . JobLockScopeTestJob::class . ':orders',
            $middleware->getLockKey($job),
        );
        $this->assertSame(
            'laravel-queue-overlap:tenant-uuid-1:orders',
            $shared->getLockKey($job),
        );
        $this->assertSame(
            'laravel-queue-overlap:' . JobLockScopeTestJob::class . ':orders',
            $global->getLockKey($job),
        );

        $seenConnection = 'sentinel';
        Queue::resolveJobLockScopeUsing(static function (object $candidate, ?string $connection) use (&$seenConnection): ?string {
            $seenConnection = $connection;

            return null;
        });

        $this->assertNull(Queue::resolveJobLockScope($job, ''));
        $this->assertNull($seenConnection);
    }
}

class JobLockScopeTestJob
{
    use Queueable;

    public string $uniqueId = 'u-1';

    public string $debounceId = 'd-1';
}
