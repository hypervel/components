<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Redis\Console\Doctor\Checks;

use Generator;
use Hypervel\Cache\Redis\Console\Doctor\Checks\CleanupVerificationCheck;
use Hypervel\Cache\Redis\Console\Doctor\DoctorContext;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Cache\RedisStore;
use Hypervel\Cache\Repository;
use Hypervel\Redis\PhpRedisClusterConnection;
use Hypervel\Redis\RedisProxy;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function str_repeat;

class CleanupVerificationCheckTest extends TestCase
{
    use VerifiesDoubles;

    public function testVerificationScansLogicalPatternsThroughTheClusterAwareHelper(): void
    {
        $connection = Double::for(PhpRedisClusterConnection::class)->strict();
        $store = Double::for(RedisStore::class)->strict();
        $storeContext = Double::for(StoreContext::class)->strict();
        $store->expects('getContext')->returns($storeContext);
        $storeContext->expects('withConnection')->resolves(static fn (callable $callback): mixed => $callback($connection));
        $storeContext->expects('registeredTags')->resolves(static function (): Generator {
            yield ['other'];
            yield ['_doctor:test:leftover'];
        });
        $context = new DoctorContext(
            cache: new Repository($store),
            store: $store,
            redis: Double::for(RedisProxy::class)->strict(),
            cachePrefix: 'cache:',
            storeName: 'redis',
        );

        foreach ([
            'cache:_doctor:test:*',
            'cache:' . str_repeat('[0-9a-f]', 32) . ':_doctor:test:*',
            'cache:_any:tag:_doctor:test:*',
            'cache:_all:tag:_doctor:test:*',
        ] as $pattern) {
            $connection->expects('safeScan')->with($pattern, 100)
                ->resolves(static function () use ($pattern): Generator {
                    if ($pattern === 'cache:_doctor:test:*') {
                        yield 'cache:_doctor:test:leftover';
                    }
                });
        }

        $result = (new CleanupVerificationCheck)->run($context);

        $this->assertFalse($result->passed());
        $this->assertSame([
            'Cleanup incomplete - 1 test key(s) remain: cache:_doctor:test:leftover',
            'Tag registry has orphaned test entries: _doctor:test:leftover',
        ], $result->failures());
    }
}
