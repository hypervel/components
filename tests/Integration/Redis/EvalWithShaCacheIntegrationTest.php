<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Redis;

use ErrorException;
use Hypervel\Foundation\Testing\Concerns\InteractsWithRedis;
use Hypervel\Redis\Exceptions\LuaScriptException;
use Hypervel\Support\Facades\Redis;
use Hypervel\Testbench\TestCase;
use Redis as PhpRedis;
use RedisException;

use function sha1;
use function uniqid;

class EvalWithShaCacheIntegrationTest extends TestCase
{
    use InteractsWithRedis;

    public function testEvalWithShaCacheExecutesScript(): void
    {
        $result = Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache(
                'return ARGV[1]',
                [],
                ['hello']
            );
        });

        $this->assertEquals('hello', $result);
    }

    public function testEvalWithShaCachePassesKeysAndArgs(): void
    {
        // Set up a key first
        Redis::set('testkey', 'testvalue');

        $result = Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache(
                'return redis.call("GET", KEYS[1])',
                ['testkey'],
                []
            );
        });

        $this->assertEquals('testvalue', $result);
    }

    public function testClusterRejectsCrossSlotScriptWithoutPoisoningConnection(): void
    {
        if (! $this->usingRedisCluster()) {
            $this->markTestSkipped('This behavior is specific to Redis Cluster.');
        }

        $connectionName = $this->createRedisConnectionWithOptions(
            'test_cross_slot_script',
            [],
            maxConnections: 1,
        );
        $redis = Redis::connection($connectionName);

        try {
            $redis->evalWithShaCache(
                'return {KEYS[1], KEYS[2]}',
                ['{a}:first', '{b}:second'],
            );
            $this->fail('Expected PhpRedis to reject keys from different hash slots.');
        } catch (ErrorException $exception) {
            $this->assertStringContainsString(
                'All keys do not map to the same slot',
                $exception->getMessage(),
            );
        }

        $this->assertTrue($redis->set('{eval-cache}:healthy', 'value'));
        $this->assertSame('value', $redis->get('{eval-cache}:healthy'));
    }

    public function testEvalWithShaCacheHandlesMultipleKeysAndArgs(): void
    {
        $result = Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache(
                'return {KEYS[1], KEYS[2], ARGV[1], ARGV[2]}',
                ['{eval-cache}:key1', '{eval-cache}:key2'],
                ['arg1', 'arg2']
            );
        });

        // Keys are prefixed by OPT_PREFIX, args are not.
        // Per-connection options override shared options (see RedisConfig::connectionConfig).
        $config = $this->app->make('config');
        $prefix = $config->get('database.redis.default.options.prefix')
            ?? $config->get('database.redis.options.prefix', '');
        $this->assertEquals([
            $prefix . '{eval-cache}:key1',
            $prefix . '{eval-cache}:key2',
            'arg1',
            'arg2',
        ], $result);
    }

    public function testEvalWithShaCacheUsesScriptCaching(): void
    {
        $script = 'return "cached"';

        // First call - should use eval (script not cached)
        $result1 = Redis::withConnection(function ($connection) use ($script) {
            return $connection->evalWithShaCache($script, [], []);
        });

        // Second call - should use evalSha (script now cached)
        $result2 = Redis::withConnection(function ($connection) use ($script) {
            return $connection->evalWithShaCache($script, [], []);
        });

        $this->assertEquals('cached', $result1);
        $this->assertEquals('cached', $result2);
    }

    public function testEvalWithShaCacheFallsBackToEvalOnNoscript(): void
    {
        // Use a unique script body so it's guaranteed to not be in the server's script cache,
        // triggering the NOSCRIPT fallback path without needing SCRIPT FLUSH (which is a
        // server-global operation unsafe for parallel testing).
        $uniqueId = uniqid('', true);
        $script = "return 'fallback_test_{$uniqueId}'";
        $sha = sha1($script);

        // Verify script is not cached (fresh unique script)
        $exists = Redis::withConnection(function ($connection) use ($sha) {
            if ($connection->isCluster()) {
                return $connection->client()->script('{eval-cache}:route', 'exists', $sha);
            }

            return $connection->client()->script('exists', $sha);
        });
        $this->assertEquals([0], $exists, 'Script should not be cached before test');

        // Call evalWithShaCache - should handle NOSCRIPT and fall back to eval
        $result = Redis::withConnection(function ($connection) use ($script) {
            return $connection->evalWithShaCache($script, ['{eval-cache}:route'], []);
        });

        $this->assertEquals("fallback_test_{$uniqueId}", $result);

        // Verify script is now cached after successful eval
        $exists = Redis::withConnection(function ($connection) use ($sha) {
            if ($connection->isCluster()) {
                return $connection->client()->script('{eval-cache}:route', 'exists', $sha);
            }

            return $connection->client()->script('exists', $sha);
        });
        $this->assertEquals([1], $exists, 'Script should be cached after eval');
    }

    public function testEvalWithShaCacheSendsTheScriptToAnOpenPipeline(): void
    {
        if ($this->usingRedisCluster()) {
            $this->markTestSkipped('Redis Cluster connections do not support pipelines.');
        }

        // A unique script is not cached, so a queued EVALSHA would reply NOSCRIPT with no chance to fall back.
        $uniqueId = uniqid('', true);
        $script = "return 'queued_test_{$uniqueId}'";

        $results = Redis::pipeline(function (PhpRedis $pipeline) use ($script): void {
            $pipeline->echo('before');
            Redis::withConnection(fn ($connection) => $connection->evalWithShaCache($script, ['{eval-cache}:route'], []));
            $pipeline->echo('after');
        });

        $this->assertSame(['before', "queued_test_{$uniqueId}", 'after'], $results);
    }

    public function testAnErrorMentioningNoscriptDoesNotReplayWrites(): void
    {
        $script = "redis.call('INCR', KEYS[1]); return redis.error_reply('ERR NOSCRIPT invalid') -- " . uniqid();

        foreach ([1, 2] as $expected) {
            try {
                Redis::evalWithShaCache($script, ['counter']);
                $this->fail('Expected the script error to propagate.');
            } catch (LuaScriptException $exception) {
                $this->assertStringContainsString('ERR NOSCRIPT invalid', $exception->getMessage());
            }

            $this->assertSame((string) $expected, Redis::get('counter'));
        }
    }

    public function testEvalWithShaCacheThrowsOnSyntaxError(): void
    {
        $this->expectException(LuaScriptException::class);
        $this->expectExceptionMessageIsOrContains('Lua script execution failed');

        Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache(
                'this is not valid lua syntax!!!',
                [],
                []
            );
        });
    }

    public function testEvalWithShaCacheThrowsOnRuntimeError(): void
    {
        $this->expectException(LuaScriptException::class);

        Redis::withConnection(function ($connection) {
            // Call a non-existent Redis command
            return $connection->evalWithShaCache(
                'return redis.call("NONEXISTENT_COMMAND")',
                [],
                []
            );
        });
    }

    public function testEvalWithShaCachePreservesPhpRedisErrorClassification(): void
    {
        try {
            Redis::withConnection(function ($connection) {
                return $connection->evalWithShaCache(
                    "return redis.error_reply('ERR application script failure')",
                );
            });

            $this->fail('Expected the application script error to be wrapped.');
        } catch (LuaScriptException $exception) {
            $this->assertStringContainsString('ERR application script failure', $exception->getMessage());
        }

        try {
            Redis::withConnection(function ($connection) {
                return $connection->evalWithShaCache(
                    "return redis.error_reply('OOM simulated server state')",
                );
            });

            $this->fail('Expected the server-state error to propagate.');
        } catch (RedisException $exception) {
            $this->assertSame('OOM simulated server state', $exception->getMessage());
        }
    }

    public function testEvalWithShaCacheReturnsNilAsFalse(): void
    {
        $result = Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache('return nil', [], []);
        });

        $this->assertFalse($result);
    }

    public function testEvalWithShaCacheReturnsTable(): void
    {
        $result = Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache(
                'return {"a", "b", "c"}',
                [],
                []
            );
        });

        $this->assertEquals(['a', 'b', 'c'], $result);
    }

    public function testEvalWithShaCacheReturnsNumber(): void
    {
        $result = Redis::withConnection(function ($connection) {
            return $connection->evalWithShaCache('return 42', [], []);
        });

        $this->assertEquals(42, $result);
    }
}
