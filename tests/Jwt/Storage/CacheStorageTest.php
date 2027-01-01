<?php

declare(strict_types=1);

namespace Hypervel\Tests\Jwt\Storage;

use BadMethodCallException;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\MemoizedStore;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\StackStoreProxy;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Cache\Repository as CacheContract;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Jwt\Blacklist;
use Hypervel\Jwt\Storage\CacheStorage;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function hash;
use function str_repeat;
use function strlen;

class CacheStorageTest extends TestCase
{
    use VerifiesDoubles;

    public function testForcedRevocationBypassesAnotherWorkersMemoAndUpperLayer(): void
    {
        $shared = new WorkerArrayStore;
        $stack = static fn () => new Repository(new StackStore([new StackStoreProxy(new WorkerArrayStore, 60), $shared]));
        $first = $stack();
        $memo = new Repository(new MemoizedStore('jwt', $first));
        $blacklist = new Blacklist(new CacheStorage($memo), refreshTTL: null, gracePeriod: 300);
        $other = new Blacklist(new CacheStorage($stack()), refreshTTL: null);
        $payload = ['jti' => 'foo'];
        $key = $this->storageKey('foo');

        $this->assertTrue($blacklist->add($payload));
        $this->assertFalse($blacklist->has($payload));
        $grace = $memo->get($key);
        $this->assertIsInt($grace['valid_until']);

        $this->assertTrue($other->addForever($payload));
        $this->assertSame($grace, $memo->get($key));
        $this->assertSame($grace, $first->get($key));
        $this->assertTrue($blacklist->has($payload));
        $this->assertTrue($blacklist->add($payload));

        $other->remove($payload);
        $this->assertFalse($blacklist->has($payload));
    }

    #[TestWith([null])]
    #[TestWith([['valid_until' => 'invalid']])]
    #[TestWith([[]])]
    public function testRefusalWithoutAConfirmedRecordIsNotSuccess(?array $existing): void
    {
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('supportsTags')->returns(false);
        $key = $this->storageKey('foo');
        $entry = ['valid_until' => 100];
        $cache->expects('add')->with($key, $entry, 60, null)->returns(false);
        $cache->expects('get')->with($key)->returns($existing);
        $cache->expects('tryPut')->with($key, 'forever', null, null)->returns(false);

        $storage = new CacheStorage($cache);
        $this->assertFalse($storage->add('foo', $entry, 60));
        $this->assertFalse($storage->forever('foo', 'forever'));
    }

    public function testIndividualRevocationsWorkWithoutTags(): void
    {
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('supportsTags')->returns(false);
        $key = $this->storageKey('foo');
        $entry = ['valid_until' => 100];
        $cache->expects('add')->with($key, $entry, 60, null)->returns(true);
        $cache->expects('get')->with($key)->returns($entry);
        $cache->expects('forget')->with($key)->throws(new RuntimeException('Deletion failed.'));

        $storage = new CacheStorage($cache);
        $this->assertTrue($storage->add('foo', $entry, 60));
        $this->assertSame($entry, $storage->get('foo'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Deletion failed.');
        $storage->destroy('foo');
    }

    public function testFailedBlacklistInvalidationPropagates(): void
    {
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('supportsTags')->returns(true);
        $cache->expects('invalidateTags')->with(['jwt_blacklist'])->throws(new RuntimeException('Deletion failed.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Deletion failed.');
        (new CacheStorage($cache))->flush();
    }

    public function testRemoveAllItemsKeepsUnrelatedCacheEntries(): void
    {
        $cache = new Repository(new ArrayStore);
        $storage = new CacheStorage($cache);

        $cache->put('foo', 'unrelated', ttl: null);
        $this->assertTrue($storage->forever('foo', 'forever'));
        $this->assertTrue($storage->add('other', ['valid_until' => 100], 60));
        $this->assertSame('forever', $storage->get('foo'));

        $storage->flush();
        $this->assertNull($storage->get('foo'));
        $this->assertNull($storage->get('other'));
        $this->assertSame('unrelated', $cache->get('foo'));
    }

    public function testRemoveAllItemsFromUntaggedStorageThrowsWithoutFlushingTheStore(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('flush')->never();
        $storage = new CacheStorage(new Repository($store));

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('This cache store does not support tags.');

        $storage->flush();
    }

    public function testLongIdentifiersFitLimitedKeyColumns(): void
    {
        $cache = Double::for(CacheContract::class)->strict();
        $cache->expects('supportsTags')->returns(false);
        $cache->expects('tryPut')->with(Argument::capture($key), 'forever', null, null)->returns(true);

        $this->assertTrue((new CacheStorage($cache))->forever(str_repeat('a', 1000), 'forever'));
        $this->assertLessThanOrEqual(255, strlen($key));
    }

    public function testIdentifiersSharingALongPrefixStayDistinct(): void
    {
        $storage = new CacheStorage(new Repository(new ArrayStore));
        $prefix = str_repeat('a', 1000);

        $storage->forever($prefix . '1', 'forever');

        $this->assertSame('forever', $storage->get($prefix . '1'));
        $this->assertNull($storage->get($prefix . '2'));
    }

    private function storageKey(string $key): string
    {
        return 'jwt_blacklist:' . hash('sha256', $key);
    }
}
