<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Webhooks\Jobs;

use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Reverb\Contracts\ApplicationProvider;
use Hypervel\Reverb\Webhooks\Contracts\WebhookSender;
use Hypervel\Reverb\Webhooks\WebhookBatchBuffer;
use Hypervel\Reverb\Webhooks\WebhookFlushScheduler;

class FlushWebhookBatchJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public readonly string $appId)
    {
    }

    public function handle(
        WebhookBatchBuffer $buffer,
        WebhookSender $sender,
        ApplicationProvider $applications,
        WebhookFlushScheduler $scheduler,
    ): void {
        // Events arriving after the claim need to be able to schedule their own flush.
        $buffer->clearFlushLock($this->appId);

        $application = $applications->findById($this->appId);
        if (! $application->hasWebhooks()) {
            return;
        }

        $config = $application->webhooks();
        $maxEvents = $config['batching']['max_events'];
        $maxBytes = $config['batching']['max_payload_bytes'];

        // Claim a batch atomically — moves events from the buffer to the processing
        // hash. Null means the buffer is empty or another flush holds a current
        // claim. If this job dies after claiming, a later flush takes the batch
        // over with the same webhook ID once the claim times out.
        $batch = $buffer->claim($this->appId, $maxEvents, $maxBytes);

        if ($batch === null) {
            return;
        }

        $sender->send($application, $config, $batch['payload']);

        // A flush that took the batch over owns it now, so this only deletes our own claim.
        $buffer->acknowledge($this->appId, $batch['token']);

        if ($buffer->hasRemaining($this->appId)) {
            $scheduler->schedule($this->appId);
        }
    }
}
