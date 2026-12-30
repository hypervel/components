<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Webhooks\Jobs;

use Hypervel\Reverb\Application;
use Hypervel\Reverb\Webhooks\Contracts\WebhookSender;
use Hypervel\Reverb\Webhooks\Jobs\FlushWebhookBatchJob;
use Hypervel\Reverb\Webhooks\Jobs\WebhookDeliveryJob;
use Hypervel\Reverb\Webhooks\WebhookBatchBuffer;
use Hypervel\Reverb\Webhooks\WebhookPayload;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\Attributes\WithEnv;
use Hypervel\Tests\Reverb\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use RuntimeException;

use function compact;

#[WithEnv('REVERB_WEBHOOK_URL', 'https://example.com/webhook')]
#[WithEnv('REVERB_WEBHOOK_BATCHING_ENABLED', 'true')]
class FlushWebhookBatchJobTest extends TestCase
{
    /**
     * Fake webhook delivery and flush jobs.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([WebhookDeliveryJob::class, FlushWebhookBatchJob::class]);
    }

    public function testClearsDebounceBeforeClaiming(): void
    {
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->expects('clearFlushLock')->with('123456')->ordered();
        $buffer->expects('claim')->ordered()->returns(null);
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);
    }

    public function testDeliversTheClaimedBatchAndAcknowledgesItsClaim(): void
    {
        $batch = $this->claimedBatch();
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($batch);
        $buffer->expects('acknowledge')->with('123456', 'claim-token');
        $buffer->allows('hasRemaining')->returns(false);
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) use ($batch) {
            return $job->payload === $batch['payload'];
        });
    }

    public function testHandsTheClaimedBatchToTheBoundSender(): void
    {
        $batch = $this->claimedBatch();
        $config = $this->webhookConfig();
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($batch);
        $buffer->expects('acknowledge')->with('123456', 'claim-token');
        $buffer->allows('hasRemaining')->returns(false);
        $sender = Double::for(WebhookSender::class)->strict();
        $sender->expects('send')->with(
            Argument::satisfies(static fn (Application $application): bool => $application->id() === '123456'),
            $config,
            Argument::same($batch['payload']),
        );

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle'], compact('buffer', 'sender'));

        Queue::assertNotPushed(WebhookDeliveryJob::class);
    }

    public function testFailedSendKeepsTheClaimForRecovery(): void
    {
        $failure = new RuntimeException('The sender could not accept the batch.');
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($this->claimedBatch());
        $buffer->expects('acknowledge')->never();
        $buffer->expects('hasRemaining')->never();
        $sender = Double::for(WebhookSender::class)->strict();
        $sender->expects('send')->throws($failure);

        try {
            $this->app->call([new FlushWebhookBatchJob('123456'), 'handle'], compact('buffer', 'sender'));
            $this->fail('Expected the sender failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        Queue::assertNotPushed(FlushWebhookBatchJob::class);
    }

    public function testBailsWhenClaimReturnsEmpty(): void
    {
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns(null);
        $buffer->expects('acknowledge')->never();
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);

        Queue::assertNotPushed(WebhookDeliveryJob::class);
    }

    public function testPendingFlushKeepsDrainingAfterBatchingIsDisabled(): void
    {
        config(['reverb.apps.apps.0.webhooks.batching.enabled' => false]);
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($this->claimedBatch());
        $buffer->allows('acknowledge');
        $buffer->allows('hasRemaining')->returns(true);
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);

        Queue::assertPushed(WebhookDeliveryJob::class);
        Queue::assertPushedOn('reverb-webhook-flush', FlushWebhookBatchJob::class);
    }

    public function testDoesNotRescheduleWhenBufferEmpty(): void
    {
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($this->claimedBatch());
        $buffer->allows('acknowledge');
        $buffer->allows('hasRemaining')->returns(false);
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);

        Queue::assertNotPushed(FlushWebhookBatchJob::class);
    }

    public function testUsesAppKeyAndSecretForSigning(): void
    {
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($this->claimedBatch());
        $buffer->allows('acknowledge');
        $buffer->allows('hasRemaining')->returns(false);
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->appKey === 'reverb-key'
                && $job->appSecret === 'reverb-secret';
        });
    }

    public function testPassesCustomHeadersToDeliveryJob(): void
    {
        config(['reverb.apps.apps.0.webhooks.headers' => ['Authorization' => 'Bearer token']]);
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->allows('clearFlushLock');
        $buffer->allows('claim')->returns($this->claimedBatch());
        $buffer->allows('acknowledge');
        $buffer->allows('hasRemaining')->returns(false);
        $this->app->instance(WebhookBatchBuffer::class, $buffer);

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle']);

        Queue::assertPushed(WebhookDeliveryJob::class, function (WebhookDeliveryJob $job) {
            return $job->headers === ['Authorization' => 'Bearer token'];
        });
    }

    public function testDisabledWebhooksDoNotClaimBufferedEvents(): void
    {
        config(['reverb.apps.apps.0.webhooks.url' => null]);
        $buffer = Double::for(WebhookBatchBuffer::class)->strict();
        $buffer->expects('clearFlushLock')->with('123456');
        $buffer->expects('claim')->never();

        $this->app->call([new FlushWebhookBatchJob('123456'), 'handle'], compact('buffer'));
        Queue::assertNothingPushed();
    }

    /**
     * Create a batch as returned by the buffer's claim.
     *
     * @return array{token: string, payload: WebhookPayload}
     */
    protected function claimedBatch(): array
    {
        return [
            'token' => 'claim-token',
            'payload' => new WebhookPayload(
                webhookId: 'batch-webhook-id',
                timeMs: 1712000000000,
                events: [
                    ['name' => 'channel_occupied', 'channel' => 'test-channel'],
                    ['name' => 'channel_vacated', 'channel' => 'test-channel'],
                ],
            ),
        ];
    }
}
