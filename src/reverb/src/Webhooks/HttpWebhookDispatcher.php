<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Webhooks;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Reverb\Application;
use Hypervel\Reverb\Contracts\Connection;
use Hypervel\Reverb\FailureReporter;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Hypervel\Reverb\Webhooks\Contracts\WebhookDispatcher;
use Hypervel\Reverb\Webhooks\Contracts\WebhookSender;
use Hypervel\Reverb\Webhooks\Jobs\FlushWebhookBatchJob;
use Hypervel\Support\Str;
use Throwable;

use function in_array;
use function is_string;
use function json_encode;
use function microtime;
use function str_ends_with;
use function str_starts_with;

class HttpWebhookDispatcher implements WebhookDispatcher
{
    /**
     * Dispatch a webhook for the given event if the app has it configured.
     */
    public function dispatch(Application $application, string $event, array $data = [], ?Connection $connection = null): void
    {
        if (! $application->hasWebhooks()) {
            return;
        }

        $webhooks = $application->webhooks();
        $allowedEvents = $webhooks['events'];

        // subscription_count has its own opt-in (webhooks.subscription_count boolean)
        // and bypasses the events allowlist — it's already gated by the caller.
        if ($event !== 'subscription_count' && ! empty($allowedEvents) && ! in_array($event, $allowedEvents, true)) {
            return;
        }

        $channelPrefix = $webhooks['filter']['channel_name_starts_with'];
        if ($channelPrefix !== null && isset($data['channel'])) {
            if (! str_starts_with($data['channel'], $channelPrefix)) {
                return;
            }
        }

        $channelSuffix = $webhooks['filter']['channel_name_ends_with'];
        if ($channelSuffix !== null && isset($data['channel'])) {
            if (! str_ends_with($data['channel'], $channelSuffix)) {
                return;
            }
        }

        $eventData = $this->buildEventData($application, $event, $data, $connection);

        try {
            if ($webhooks['batching']['enabled']) {
                $buffer = app(WebhookBatchBuffer::class);
                $shouldSchedule = $buffer->appendAndCheckSchedule($application->id(), $eventData);

                if ($shouldSchedule) {
                    try {
                        FlushWebhookBatchJob::dispatch($application->id(), $webhooks)
                            ->onQueue('reverb-webhook-flush')
                            ->delay(now()->addMilliseconds(
                                $webhooks['batching']['max_delay_ms']
                            ));
                    } catch (Throwable $exception) {
                        try {
                            // The append is durable; release only the lock acquired by this call.
                            $buffer->clearFlushLock($application->id());
                        } catch (Throwable $cleanupFailure) {
                            $exception = Coroutine::preferCancellation($exception, $cleanupFailure);
                        }

                        throw $exception;
                    }
                }
            } else {
                $payload = new WebhookPayload(
                    webhookId: (string) Str::orderedUuid(),
                    timeMs: (int) (microtime(true) * 1000),
                    events: [$eventData],
                );

                app(WebhookSender::class)->send($application, $webhooks, $payload);
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // A delivery failure must not interrupt the WebSocket operation that triggered it.
            FailureReporter::report($exception);
        }
    }

    /**
     * Build the per-event data array matching the Pusher webhook spec.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function buildEventData(
        Application $application,
        string $event,
        array $data,
        ?Connection $connection,
    ): array {
        $eventData = ['name' => $event];

        if (isset($data['channel'])) {
            $eventData['channel'] = $data['channel'];
        }

        if (isset($data['user_id'])) {
            $eventData['user_id'] = (string) $data['user_id'];
        }

        if ($event === 'client_event') {
            if (isset($data['event'])) {
                $eventData['event'] = $data['event'];
            }

            if (isset($data['data'])) {
                $eventData['data'] = is_string($data['data'])
                    ? $data['data']
                    : json_encode($data['data']);
            }

            if ($connection !== null) {
                $eventData['socket_id'] = $connection->id();
            }

            $this->enrichClientEventUserId($application, $eventData, $connection);
        }

        if ($event === 'subscription_count' && isset($data['subscription_count'])) {
            $eventData['subscription_count'] = $data['subscription_count'];
        }

        return $eventData;
    }

    /**
     * Add the authenticated user ID for presence-channel client events.
     *
     * @param array<string, mixed> $eventData
     */
    protected function enrichClientEventUserId(Application $application, array &$eventData, ?Connection $connection): void
    {
        if ($connection === null
            || isset($eventData['user_id'])
            || ! isset($eventData['channel'])
            || ! is_string($eventData['channel'])
            || ! str_starts_with($eventData['channel'], 'presence-')
        ) {
            return;
        }

        $channel = app(ChannelManager::class)->for($application)->find($eventData['channel']);
        $userId = $channel?->find($connection)?->data('user_id');

        if ($userId !== null && $userId !== '') {
            $eventData['user_id'] = (string) $userId;
        }
    }
}
