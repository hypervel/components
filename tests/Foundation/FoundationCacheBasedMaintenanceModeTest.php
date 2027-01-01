<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Hypervel\Contracts\Cache\Repository;
use Hypervel\Foundation\CacheBasedMaintenanceMode;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

class FoundationCacheBasedMaintenanceModeTest extends TestCase
{
    use VerifiesDoubles;

    public function testItDeterminesWhetherMaintenanceModeIsActive(): void
    {
        $cache = Double::for(Repository::class)->strict();

        $manager = new CacheBasedMaintenanceMode($cache, 'key');

        $cache->expects('has')->with('key')->times(2)->returns(false, true);
        $this->assertFalse($manager->active());

        $this->assertTrue($manager->active());
    }

    public function testItRetrievesPayloadFromCache(): void
    {
        $cache = Double::for(Repository::class)->strict();

        $manager = new CacheBasedMaintenanceMode($cache, 'key');

        $cache->expects('get')->with('key')->returns(['payload']);
        $this->assertSame(['payload'], $manager->data());
    }

    public function testItReturnsEmptyPayloadWhenCacheKeyIsMissing(): void
    {
        $cache = Double::for(Repository::class)->strict();

        $manager = new CacheBasedMaintenanceMode($cache, 'key');

        $cache->expects('get')->with('key')->returns(null);
        $this->assertSame([], $manager->data());
    }

    public function testItStoresPayloadInCache(): void
    {
        $cache = Double::for(Repository::class)->strict();
        $cache->expects('put')->with('key', ['payload'], null);

        $manager = new CacheBasedMaintenanceMode($cache, 'key');
        $manager->activate(['payload']);
    }

    public function testItRemovesPayloadFromCache(): void
    {
        $cache = Double::for(Repository::class)->strict();
        $cache->expects('forget')->with('key');

        $manager = new CacheBasedMaintenanceMode($cache, 'key');
        $manager->deactivate();
    }

    public function testItFailsWhenPayloadCannotBeStored(): void
    {
        $cache = Double::for(Repository::class)->strict();
        $cache->expects('put')->with('key', ['payload'], null)->throws(new RuntimeException('Cache operation failed.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Cache operation failed.');

        (new CacheBasedMaintenanceMode($cache, 'key'))->activate(['payload']);
    }

    public function testItFailsWhenPayloadCannotBeRemoved(): void
    {
        $cache = Double::for(Repository::class)->strict();
        $cache->expects('forget')->with('key')->throws(new RuntimeException('Cache operation failed.'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Cache operation failed.');

        (new CacheBasedMaintenanceMode($cache, 'key'))->deactivate();
    }
}
