<?php

declare(strict_types=1);

namespace Hypervel\Tests\LaravelBridge\Fixtures;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Support\Facades\Context;

class RecordOrder implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /**
     * Create a new order job.
     */
    public function __construct(public int $orderId)
    {
    }

    /**
     * Get the order identifier.
     */
    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    /**
     * Get the name used for lock keys.
     */
    public function displayName(): string
    {
        return 'orders';
    }

    /**
     * Record the trace that reached the job.
     */
    public function handle(Repository $cache): void
    {
        $cache->put('order:' . $this->orderId, Context::get('trace_id'), ttl: null);
    }
}
