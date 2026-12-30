<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Webhooks;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Queue\QueueManager;
use Hypervel\Reverb\Webhooks\Jobs\FlushWebhookBatchJob;
use Hypervel\Support\FailureReporter;
use Throwable;

class WebhookFlushScheduler
{
    private readonly string $connection;

    private readonly string $queue;

    public function __construct(QueueManager $queues, private readonly Dispatcher $bus)
    {
        [$this->connection, $this->queue] = $queues->resolveDurableRoute(
            FlushWebhookBatchJob::class,
            'reverb-webhook-flush',
            requiresDelay: true,
        );
    }

    public function schedule(string $appId, ?WebhookBatchBuffer $lockedBuffer = null, int $delayMs = 0): void
    {
        $job = (new FlushWebhookBatchJob($appId))->onConnection($this->connection)->onQueue($this->queue);

        try {
            if ($delayMs > 0) {
                $job->delay(now()->addMilliseconds($delayMs));
            }

            $this->bus->dispatch($job);
        } catch (Throwable $exception) {
            try {
                $lockedBuffer?->clearFlushLock($appId);
            } catch (Throwable $cleanupFailure) {
                $exception = FailureReporter::preferCancellation($exception, $cleanupFailure);
            }

            throw $exception;
        }
    }
}
