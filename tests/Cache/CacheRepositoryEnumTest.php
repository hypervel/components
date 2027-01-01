<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use stdClass;

enum CacheRepositoryEnumTestKeyBackedEnum: string
{
    case UserProfile = 'user-profile';
    case Settings = 'settings';
}

enum CacheRepositoryEnumTestKeyIntBackedEnum: int
{
    case Zero = 0;
    case Counter = 1;
    case Stats = 2;
}

enum CacheRepositoryEnumTestKeyUnitEnum
{
    case Dashboard;
    case Analytics;
}

enum CacheRepositoryEnumTestTagBackedEnum: string
{
    case Users = 'users';
    case Posts = 'posts';
}

enum CacheRepositoryEnumTestTagIntBackedEnum: int
{
    case Zero = 0;
    case Reports = 1;
}

class CacheRepositoryEnumTest extends TestCase
{
    use VerifiesDoubles;

    public function testGetWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('user-profile')->returns('cached-value');

        $this->assertSame('cached-value', $repo->get(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));
    }

    public function testGetWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('Dashboard')->returns('dashboard-data');

        $this->assertSame('dashboard-data', $repo->get(CacheRepositoryEnumTestKeyUnitEnum::Dashboard));
    }

    public function testGetWithIntBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('1')->returns('counter-value');

        $this->assertSame('counter-value', $repo->get(CacheRepositoryEnumTestKeyIntBackedEnum::Counter));
    }

    public function testZeroBackedEnumAndStringInteroperability(): void
    {
        $repo = new Repository(new ArrayStore);

        $repo->put(CacheRepositoryEnumTestKeyIntBackedEnum::Zero, 'zero-value', 60);

        $this->assertSame('zero-value', $repo->get('0'));
        $this->assertSame('zero-value', $repo->get(CacheRepositoryEnumTestKeyIntBackedEnum::Zero));
    }

    public function testIntegerBackedEnumIdentifiersWorkAcrossRepositoryOperations(): void
    {
        $repo = new Repository(new ArrayStore);

        $this->assertTrue($repo->add(CacheRepositoryEnumTestKeyIntBackedEnum::Counter, 1, 60));
        $this->assertSame(2, $repo->increment(CacheRepositoryEnumTestKeyIntBackedEnum::Counter));
        $this->assertSame(1, $repo->increment(CacheRepositoryEnumTestKeyIntBackedEnum::Counter, -1));
        $this->assertTrue($repo->touch(CacheRepositoryEnumTestKeyIntBackedEnum::Counter, 60));
        $this->assertSame(1, $repo->pull(CacheRepositoryEnumTestKeyIntBackedEnum::Counter));

        $this->assertSame('remembered', $repo->remember(
            CacheRepositoryEnumTestKeyIntBackedEnum::Stats,
            60,
            fn () => 'remembered'
        ));

        $this->assertSame('fresh', $repo->staleWhileRevalidate(
            CacheRepositoryEnumTestKeyIntBackedEnum::Zero,
            60,
            120,
            5,
            fn () => 'fresh'
        ));

        $this->assertSame('locked', $repo->withoutOverlapping(
            CacheRepositoryEnumTestKeyIntBackedEnum::Zero,
            fn () => 'locked',
            lockFor: 5,
        ));
    }

    public function testIntegerBackedEnumTypedGetterThrowsTheIntendedDiagnostic(): void
    {
        $repo = new Repository(new ArrayStore);
        $repo->put(CacheRepositoryEnumTestKeyIntBackedEnum::Counter, new stdClass, 60);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Cache value for key [1] must be a string, object given.');

        $repo->string(CacheRepositoryEnumTestKeyIntBackedEnum::Counter);
    }

    public function testGetManyPreservesStringAndNumericEnumIdentifiersAndDefaults(): void
    {
        $repo = new Repository(new ArrayStore);
        $repo->put('1', 'stored', 60);
        $repo->put('user-profile', 'profile', 60);

        $this->assertSame([
            1 => 'stored',
            'user-profile' => 'profile',
            0 => 'fallback',
        ], $repo->getMany([
            CacheRepositoryEnumTestKeyIntBackedEnum::Counter,
            CacheRepositoryEnumTestKeyBackedEnum::UserProfile,
            CacheRepositoryEnumTestKeyIntBackedEnum::Zero,
        ], 'fallback'));
    }

    public function testArrayStoreManyReadsNumericStringKeys(): void
    {
        $store = new ArrayStore;
        $store->put('0', 'zero', 60);
        $store->put('1', 'one', 60);

        $this->assertSame([
            0 => 'zero',
            1 => 'one',
        ], $store->many(['0', '1']));
    }

    public function testCacheEventsNormalizeIntegerBackedEnumKeys(): void
    {
        $event = new CacheHit('array', CacheRepositoryEnumTestKeyIntBackedEnum::Zero, 'value');

        $this->assertSame('0', $event->key);
    }

    public function testHasWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('user-profile')->returns('value');

        $this->assertTrue($repo->has(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));
    }

    public function testHasWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('Dashboard')->returns(null);

        $this->assertFalse($repo->has(CacheRepositoryEnumTestKeyUnitEnum::Dashboard));
    }

    public function testMissingWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('settings')->returns(null);

        $this->assertTrue($repo->missing(CacheRepositoryEnumTestKeyBackedEnum::Settings));
    }

    public function testPutWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->with('user-profile', 'value', 60)->returns(true);

        $this->assertTrue($repo->tryPut(CacheRepositoryEnumTestKeyBackedEnum::UserProfile, 'value', 60));
    }

    public function testPutWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->with('Dashboard', 'data', 120)->returns(true);

        $this->assertTrue($repo->tryPut(CacheRepositoryEnumTestKeyUnitEnum::Dashboard, 'data', 120));
    }

    public function testRequiredPutWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('put')->with('settings', 'config', 300)->returns(true);

        $repo->put(CacheRepositoryEnumTestKeyBackedEnum::Settings, 'config', 300);
    }

    public function testAddWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('add')->with('user-profile', 'new-value', 60)->returns(true);

        $this->assertTrue($repo->add(CacheRepositoryEnumTestKeyBackedEnum::UserProfile, 'new-value', 60));
    }

    public function testAddWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('add')->with('Analytics', 'data', 60)->returns(true);

        $this->assertTrue($repo->add(CacheRepositoryEnumTestKeyUnitEnum::Analytics, 'data', 60));
    }

    public function testIncrementWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('increment')->with('user-profile', 1)->returns(2);

        $this->assertSame(2, $repo->increment(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));
    }

    public function testIncrementWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('increment')->with('Dashboard', 5)->returns(10);

        $this->assertSame(10, $repo->increment(CacheRepositoryEnumTestKeyUnitEnum::Dashboard, 5));
    }

    public function testNegativeIncrementWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('increment')->with('settings', -1)->returns(4);

        $this->assertSame(4, $repo->increment(CacheRepositoryEnumTestKeyBackedEnum::Settings, -1));
    }

    public function testNegativeIncrementWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('increment')->with('Analytics', -3)->returns(7);

        $this->assertSame(7, $repo->increment(CacheRepositoryEnumTestKeyUnitEnum::Analytics, -3));
    }

    public function testPermanentPutWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forever')->with('user-profile', 'permanent')->returns(true);

        $this->assertTrue($repo->tryPut(CacheRepositoryEnumTestKeyBackedEnum::UserProfile, 'permanent', ttl: null));
    }

    public function testPermanentPutWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forever')->with('Dashboard', 'forever-data')->returns(true);

        $this->assertTrue($repo->tryPut(CacheRepositoryEnumTestKeyUnitEnum::Dashboard, 'forever-data', ttl: null));
    }

    public function testRememberWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('settings')->returns(null);
        $repo->getStore()->expects('put')->with('settings', 'computed', 60)->returns(true);

        $result = $repo->remember(CacheRepositoryEnumTestKeyBackedEnum::Settings, 60, fn () => 'computed');

        $this->assertSame('computed', $result);
    }

    public function testRememberWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('Analytics')->returns(null);
        $repo->getStore()->expects('put')->with('Analytics', 'analytics-data', 120)->returns(true);

        $result = $repo->remember(CacheRepositoryEnumTestKeyUnitEnum::Analytics, 120, fn () => 'analytics-data');

        $this->assertSame('analytics-data', $result);
    }

    public function testRememberWithNullLifetimeAndBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('user-profile')->returns(null);
        $repo->getStore()->expects('forever')->with('user-profile', 'forever-value')->returns(true);

        $result = $repo->remember(CacheRepositoryEnumTestKeyBackedEnum::UserProfile, null, fn () => 'forever-value');

        $this->assertSame('forever-value', $result);
    }

    public function testRememberWithNullLifetimeAndUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('Dashboard')->returns(null);
        $repo->getStore()->expects('forever')->with('Dashboard', 'stored')->returns(true);

        $result = $repo->remember(CacheRepositoryEnumTestKeyUnitEnum::Dashboard, null, fn () => 'stored');

        $this->assertSame('stored', $result);
    }

    public function testForgetWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('user-profile')->returns(true);

        $repo->forget(CacheRepositoryEnumTestKeyBackedEnum::UserProfile);
    }

    public function testForgetWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('Dashboard')->returns(true);

        $repo->forget(CacheRepositoryEnumTestKeyUnitEnum::Dashboard);
    }

    public function testForgetManyWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('forget')->with('settings')->returns(true);

        $repo->forgetMany([CacheRepositoryEnumTestKeyBackedEnum::Settings]);
    }

    public function testPullWithBackedEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('user-profile')->returns('pulled-value');
        $repo->getStore()->expects('forget')->with('user-profile')->returns(true);

        $this->assertSame('pulled-value', $repo->pull(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));
    }

    public function testPullWithUnitEnum(): void
    {
        $repo = $this->getRepository();
        $repo->getStore()->expects('get')->with('Analytics')->returns('analytics');
        $repo->getStore()->expects('forget')->with('Analytics')->returns(true);

        $this->assertSame('analytics', $repo->pull(CacheRepositoryEnumTestKeyUnitEnum::Analytics));
    }

    public function testBackedEnumAndStringInteroperability(): void
    {
        $repo = new Repository(new ArrayStore);

        // Store with enum
        $repo->put(CacheRepositoryEnumTestKeyBackedEnum::UserProfile, 'enum-stored', 60);

        // Retrieve with string (the enum value)
        $this->assertSame('enum-stored', $repo->get('user-profile'));

        // Store with string
        $repo->put('settings', 'string-stored', 60);

        // Retrieve with enum
        $this->assertSame('string-stored', $repo->get(CacheRepositoryEnumTestKeyBackedEnum::Settings));
    }

    public function testUnitEnumAndStringInteroperability(): void
    {
        $repo = new Repository(new ArrayStore);

        // Store with enum
        $repo->put(CacheRepositoryEnumTestKeyUnitEnum::Dashboard, 'enum-stored', 60);

        // Retrieve with string (the enum name)
        $this->assertSame('enum-stored', $repo->get('Dashboard'));

        // Store with string
        $repo->put('Analytics', 'string-stored', 60);

        // Retrieve with enum
        $this->assertSame('string-stored', $repo->get(CacheRepositoryEnumTestKeyUnitEnum::Analytics));
    }

    public function testTagsNormalizeAndDeduplicateBackedValuesBeforeStorage(): void
    {
        $store = Double::for(ArrayStore::class)->strict();
        $store->allows('supportsTags')->returns(true);
        $store->expects('put')->with('key', 'value', 60, ['users', 'posts', '0', '1', 'custom'])->returns(true);
        $store->expects('invalidateTags')->with(['0', 'users'])->returns(true);
        $cache = new Repository($store);

        $cache->put('key', 'value', 60, tags: [
            CacheRepositoryEnumTestTagBackedEnum::Users,
            CacheRepositoryEnumTestTagBackedEnum::Posts,
            CacheRepositoryEnumTestTagIntBackedEnum::Zero,
            CacheRepositoryEnumTestTagIntBackedEnum::Reports,
            'custom',
            'users',
            '0',
        ]);
        $cache->invalidateTags(['0', CacheRepositoryEnumTestTagBackedEnum::Users, CacheRepositoryEnumTestTagIntBackedEnum::Zero]);
    }

    public function testUnitEnumIsAKeyButCannotBeATag(): void
    {
        $cache = new Repository(new ArrayStore);
        $this->expectException(InvalidArgumentException::class);
        $cache->invalidateTags([CacheRepositoryEnumTestKeyUnitEnum::Dashboard]);
    }

    public function testTaggedCacheOperationsWithEnumKeys(): void
    {
        $cache = new Repository(new ArrayStore);
        $key = CacheRepositoryEnumTestKeyBackedEnum::UserProfile;
        $cache->put($key, 'tagged-value', 60, tags: [CacheRepositoryEnumTestTagBackedEnum::Users]);

        $this->assertSame('tagged-value', $cache->get($key));
        $this->assertSame('tagged-value', $cache->get('user-profile'));
        $cache->invalidateTags(['users']);
        $this->assertNull($cache->get($key));
    }

    public function testNamedOperationsWithBackedEnum(): void
    {
        $repo = new Repository(new ArrayStore);

        $repo->put(CacheRepositoryEnumTestKeyBackedEnum::UserProfile, 'offset-value', ttl: null);

        $this->assertSame('offset-value', $repo->get(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));

        $this->assertTrue($repo->has(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));

        $repo->forget(CacheRepositoryEnumTestKeyBackedEnum::UserProfile);
        $this->assertFalse($repo->has(CacheRepositoryEnumTestKeyBackedEnum::UserProfile));
    }

    public function testNamedOperationsWithUnitEnum(): void
    {
        $repo = new Repository(new ArrayStore);

        $repo->put(CacheRepositoryEnumTestKeyUnitEnum::Dashboard, 'dashboard-data', ttl: null);

        $this->assertSame('dashboard-data', $repo->get(CacheRepositoryEnumTestKeyUnitEnum::Dashboard));
        $this->assertTrue($repo->has(CacheRepositoryEnumTestKeyUnitEnum::Dashboard));
    }

    protected function getRepository(): Repository
    {
        $dispatcher = Double::for(Dispatcher::class)->strict();
        $dispatcher->allows('hasListeners')->returns(true);
        $dispatcher->allows('dispatch')->with(Argument::any())->returns(null);
        $repository = new Repository(Double::for(Store::class)->strict());

        $repository->setEventDispatcher($dispatcher);

        return $repository;
    }
}
