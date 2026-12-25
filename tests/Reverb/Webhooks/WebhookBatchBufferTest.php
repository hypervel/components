<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Webhooks;

use Hypervel\Redis\RedisProxy;
use Hypervel\Reverb\Webhooks\WebhookBatchBuffer;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class WebhookBatchBufferTest extends TestCase
{
    use VerifiesDoubles;

    public function testFailedLengthReadKeepsTheBufferScheduledForFlushing(): void
    {
        $redis = Double::for(WebhookRedisProxy::class)->strict();
        $redis->expects('llen')->returns(false);

        $this->assertTrue((new WebhookBatchBuffer($redis))->hasRemaining('app'));
    }
}

abstract class WebhookRedisProxy extends RedisProxy
{
    /**
     * Get the number of events in the buffer.
     */
    abstract public function llen(string $key): false|int;
}
