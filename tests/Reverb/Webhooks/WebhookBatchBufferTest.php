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

    public function testUnconfirmedResultKeepsTheBufferScheduledForFlushing(): void
    {
        $redis = Double::for(WebhookRedisProxy::class)->strict();
        $redis->expects('evalWithShaCache')->returns(false);

        $this->assertTrue((new WebhookBatchBuffer($redis))->acknowledgeAndCheckRemaining('app', 'claim'));
    }
}

abstract class WebhookRedisProxy extends RedisProxy
{
    abstract public function evalWithShaCache(string $script, array $keys, array $arguments): mixed;
}
