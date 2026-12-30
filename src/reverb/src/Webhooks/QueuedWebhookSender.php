<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Webhooks;

use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Queue\QueueManager;
use Hypervel\Reverb\Application;
use Hypervel\Reverb\Webhooks\Contracts\WebhookSender;
use Hypervel\Reverb\Webhooks\Jobs\WebhookDeliveryJob;
use SensitiveParameter;

class QueuedWebhookSender implements WebhookSender
{
    private readonly string $connection;

    private readonly string $queue;

    public function __construct(QueueManager $queues, private readonly Dispatcher $bus)
    {
        [$this->connection, $this->queue] = $queues->resolveDurableRoute(
            WebhookDeliveryJob::class,
            'reverb-webhooks',
            requiresDelay: false,
        );
    }

    public function send(Application $application, #[SensitiveParameter] array $config, WebhookPayload $payload): void
    {
        $job = new WebhookDeliveryJob(
            $payload,
            $config['url'],
            $application->key(),
            $application->secret(),
            $config['retries'],
            $config['retry_delay'],
            $config['timeout'],
            $config['headers'],
        );

        $this->bus->dispatch($job->onConnection($this->connection)->onQueue($this->queue));
    }
}
