<?php

declare(strict_types=1);

namespace Hypervel\Tests\RateLimiter;

use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\RateLimiter\Backoff;
use Hypervel\RateLimiter\Cooldown;
use Hypervel\RateLimiter\LeakyBucket;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RedisStore;
use Hypervel\RateLimiter\SlidingWindow;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Tests\Redis\Fixtures\PhpRedisConnectionStub;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use Redis;
use RedisException;
use UnexpectedValueException;

use function compact;

class RedisStoreTest extends TestCase
{
    use VerifiesDoubles;

    public function testFixedWindowUsesOneKeyAndCanonicalArguments(): void
    {
        $captured = [];
        $store = $this->store([1, 10, 7, 0, 60_000_000], $captured);

        $result = $store->consume('physical-key', Limit::perMinute(10)->cost(3));

        $this->assertTrue($result->allowed());
        $this->assertSame(7, $result->remaining());
        $this->assertSame(['physical-key'], $captured['keys']);
        $this->assertSame(['consume', '3', '10', '60000'], $captured['arguments']);
    }

    public function testLeakyBucketUsesOneKeyAndMicrosecondArguments(): void
    {
        $captured = [];
        $store = $this->store([0, 20, 5, 250_000, 1_000_000], $captured);
        $policy = LeakyBucket::perSecond(10)->burst(20)->cost(3);

        $result = $store->inspect('physical-key', $policy);

        $this->assertTrue($result->denied());
        $this->assertSame(5, $result->remaining());
        $this->assertSame(['physical-key'], $captured['keys']);
        $this->assertSame(['inspect', '3', '10', '1000000', '20'], $captured['arguments']);
    }

    public function testSlidingWindowUsesOneKeyAndWindowArguments(): void
    {
        $captured = [];
        $store = $this->store([1, 10, 7, 0, 120_000_000], $captured);
        $policy = SlidingWindow::perMinute(10)->cost(3);

        $result = $store->consume('physical-key', $policy);

        $this->assertTrue($result->allowed());
        $this->assertSame(7, $result->remaining());
        $this->assertSame(['physical-key'], $captured['keys']);
        $this->assertSame(['consume', '3', '10', '60'], $captured['arguments']);
    }

    public function testBackoffReturnsItsFailureCountAndDelay(): void
    {
        $captured = [];
        $store = $this->store([0, 5, 0, 8_000_000, 0], $captured);
        $backoff = Backoff::exponential(
            after: 3,
            initialDelay: 2,
            maxDelay: 8,
            resetAfter: 20,
        );

        $result = $store->recordFailure('physical-key', $backoff);

        $this->assertTrue($result->denied());
        $this->assertSame(5, $result->failures());
        $this->assertSame(8, $result->retryAfter());
        $this->assertSame(['failure', '3', '2000000', '8000000', '20000000'], $captured['arguments']);
    }

    public function testGroupUsesOneScriptAndPreservesRepeatedKeys(): void
    {
        $captured = [];
        $store = $this->store([[1, 10, 8, 0, 60_000_000], [1, 10, 5, 0, 60_000_000]], $captured);

        $results = $store->consumeMany([
            ['key' => 'same-key', 'policy' => Limit::perMinute(10)->cost(2)],
            ['key' => 'same-key', 'policy' => Limit::perMinute(10)->cost(3)],
        ]);

        $this->assertSame(['same-key', 'same-key'], $captured['keys']);
        $this->assertSame(['fixed', '2', '10', '60000', '0', 'fixed', '3', '10', '60000', '0'], $captured['arguments']);
        $this->assertSame(8, $results[0]->remaining());
        $this->assertSame(5, $results[1]->remaining());
    }

    public function testClusterReusesOneConnectionAndStopsAtTheFirstDenialInEitherPass(): void
    {
        foreach ([false, true] as $denyDuringConsume) {
            $redis = Double::for(RedisFactory::class)->strict();
            $proxy = Double::for(RedisProxy::class)->strict();
            $connection = Double::for(RedisConnection::class)->strict();
            $redis->expects('connection')->with('limiter')->returns($proxy);
            $proxy->allows('ensureNotQueueing');
            $proxy->expects('withConnection')->with(Argument::type('callable'), false)
                ->resolves(static fn (callable $callback): mixed => $callback($connection));
            $connection->expects('isCluster')->returns(true);
            $operations = [];
            $connection->expects('evalWithShaCache')->times($denyDuringConsume ? 4 : 2)
                ->resolves(static function (string $script, array $keys, array $arguments) use (&$operations, $denyDuringConsume): array {
                    $operations[] = [$arguments[0], $keys[0]];
                    $denied = $keys[0] === 'tenant' && (! $denyDuringConsume || $arguments[0] === 'consume');

                    return [$denied ? 0 : 1, 10, $denied ? 0 : 9, $denied ? 60_000_000 : 0, 60_000_000];
                });

            $results = (new RedisStore($redis, 'limiter'))->consumeMany([
                ['key' => 'global', 'policy' => Limit::perMinute(10)],
                ['key' => 'tenant', 'policy' => Limit::perMinute(10)],
            ]);

            $this->assertTrue($results[0]->allowed());
            $this->assertTrue($results[1]->denied());
            $this->assertSame($denyDuringConsume
                ? [['inspect', 'global'], ['inspect', 'tenant'], ['consume', 'global'], ['consume', 'tenant']]
                : [['inspect', 'global'], ['inspect', 'tenant']], $operations);
        }
    }

    public function testCooldownUsesMicrosecondArgumentsAndReturnsItsDelay(): void
    {
        $captured = [];
        $store = $this->store([0, 0, 0, 5_000_000, 0], $captured);

        $result = $store->block('physical-key', 5_000_000);

        $this->assertTrue($result->denied());
        $this->assertSame(5, $result->retryAfter());
        $this->assertSame(['block', '5000000'], $captured['arguments']);

        $captured = [];
        $inspection = $this->store([1, 0, 0, 0, 0], $captured)
            ->inspect('physical-key', Cooldown::for('provider'));

        $this->assertTrue($inspection->allowed());
        $this->assertSame(['inspect', '0'], $captured['arguments']);
    }

    public function testMalformedTuplesFailExplicitly(): void
    {
        foreach ([
            false,
            null,
            [1, 10, 9],
            [2, 10, 9, 0, 1],
            [1, 10, -1, 0, 1],
            ['1', 10, 9, 0, 1],
            [1, 11, 9, 0, 1],
        ] as $response) {
            try {
                $captured = [];
                $this->store($response, $captured)->consume('key', Limit::perMinute(10));
                $this->fail('Expected an invalid Redis result exception.');
            } catch (UnexpectedValueException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[TestWith([1])]
    #[TestWith([0])]
    #[TestWith([false])]
    public function testClearDeletesThePhysicalKeyOnTheConfiguredConnection(false|int $reply): void
    {
        $redis = Double::for(RedisFactory::class)->strict();
        $proxy = Double::for(RedisProxy::class)->strict();
        $client = Double::for(Redis::class)->strict();
        $connection = (new PhpRedisConnectionStub)->setActiveConnection($client)->shouldTransform(false);

        $redis->expects('connection')->with('limiter')->returns($proxy);
        $proxy->allows('ensureNotQueueing');
        $proxy->expects('withConnection')
            ->with(Argument::type('callable'), false)
            ->resolves(static fn (callable $callback): mixed => $callback($connection));
        $client->expects('del')->with('physical-key')->returns($reply);

        if ($reply === false) {
            $client->allows('getLastError')->returns('NOREPLICAS Not enough good replicas to write.');
            $this->expectException(RedisException::class);
        }

        $this->assertSame($reply === 1, (new RedisStore($redis, 'limiter'))->clear('physical-key'));
    }

    private function store(mixed $response, array &$captured): RedisStore
    {
        $redis = Double::for(RedisFactory::class)->strict();
        $proxy = Double::for(RedisProxy::class)->strict();
        $connection = Double::for(RedisConnection::class)->strict();
        $connection->allows('isCluster')->returns(false);

        $redis->expects('connection')->with('limiter')->returns($proxy);
        $proxy->allows('ensureNotQueueing');
        $proxy->expects('withConnection')
            ->with(Argument::type('callable'), false)
            ->resolves(static fn (callable $callback): mixed => $callback($connection));
        $connection->expects('evalWithShaCache')
            ->resolves(static function (string $script, array $keys, array $arguments) use ($response, &$captured): mixed {
                $captured = compact('keys', 'arguments');

                return $response;
            });

        return new RedisStore($redis, 'limiter');
    }
}
