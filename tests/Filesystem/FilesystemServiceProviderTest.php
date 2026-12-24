<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use Hypervel\Config\Repository;
use Hypervel\Filesystem\FilesystemServiceProvider;
use Hypervel\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Facade;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function array_merge;
use function array_reverse;

class FilesystemServiceProviderTest extends TestCase
{
    protected Application $app;

    #[DataProvider('overlappingRouteProvider')]
    public function testOverlappingRoutesMatchTheMostSpecificDisk(string $method, bool $childFirst): void
    {
        $disks = [
            'parent' => ['url' => '/storage'],
            'child' => ['url' => '/storage/reports'],
        ];

        $provider = $this->provider($childFirst ? array_reverse($disks, true) : $disks);
        $provider->boot();
        $this->app->boot();

        $routes = $this->app->make('router')->getRoutes();
        $suffix = $method === 'PUT' ? '.upload' : '';
        $child = $routes->match(Request::create('/storage/reports/nested/annual.pdf', $method));
        $parent = $routes->match(Request::create('/storage/other.pdf', $method));

        $this->assertSame('storage.child' . $suffix, $child->getName());
        $this->assertSame('nested/annual.pdf', $child->parameter('path'));
        $this->assertSame('storage.parent' . $suffix, $parent->getName());
        $this->assertSame('other.pdf', $parent->parameter('path'));
    }

    public static function overlappingRouteProvider(): array
    {
        return [
            'download, parent configured first' => ['GET', false],
            'download, child configured first' => ['GET', true],
            'upload, parent configured first' => ['PUT', false],
            'upload, child configured first' => ['PUT', true],
        ];
    }

    public function testRoutesAreSortedByDescendingUriLengthThenLexicographically(): void
    {
        $provider = $this->provider([
            'zebra' => ['url' => 'https://example.com/zzz/'],
            'short' => ['url' => '/a'],
            'long' => ['url' => '/storage/nested'],
            'alpha' => ['url' => '/aaa'],
            'middle' => ['url' => '/mmm'],
        ]);
        $provider->boot();
        $this->app->boot();

        $names = array_map(fn ($route) => $route->getName(), $this->app->make('router')->getRoutes()->getRoutes());

        $this->assertSame([
            'storage.long', 'storage.long.upload',
            'storage.alpha', 'storage.alpha.upload',
            'storage.middle', 'storage.middle.upload',
            'storage.zebra', 'storage.zebra.upload',
            'storage.short', 'storage.short.upload',
        ], $names);
    }

    #[DataProvider('conflictingUriProvider')]
    public function testConflictingUrisFailBeforeAnyRoutesAreRegistered(array $disks): void
    {
        $provider = $this->provider($disks);

        try {
            $provider->boot();
            $this->fail('Expected conflicting file serving URIs to be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringEndsWith('Each served disk must have a unique URL.', $e->getMessage());
            $this->app->boot();
            $this->assertCount(0, $this->app->make('router')->getRoutes());
        }
    }

    public static function conflictingUriProvider(): array
    {
        return [
            'identical paths' => [[
                'first' => ['url' => '/aaa'],
                'second' => ['url' => '/aaa'],
            ]],
            'duplicates separated by an equal-length path' => [[
                'first' => ['url' => '/aaa'],
                'middle' => ['url' => '/bbb'],
                'last' => ['url' => '/aaa'],
            ]],
            'trailing slash is ignored' => [[
                'first' => ['url' => '/storage/files/'],
                'second' => ['url' => '/storage/files'],
            ]],
            'missing leading slash is ignored' => [[
                'first' => [],
                'second' => ['url' => 'storage/'],
            ]],
            'default prefix conflicts with an explicit prefix' => [[
                'first' => [],
                'second' => ['url' => '/storage'],
            ]],
            'different hosts with identical route paths' => [[
                'first' => ['url' => 'https://first.example.com/storage'],
                'second' => ['url' => 'https://second.example.com/storage'],
            ]],
        ];
    }

    // Hypervel serves disks of any driver, so upstream's non-local disk case does not apply.
    public function testDisabledDisksDoNotParticipateInSortingOrConflictDetection(): void
    {
        $provider = $this->provider([
            'disabled' => ['serve' => false],
            'not_enabled' => ['serve' => null],
            'local' => [],
        ]);
        $this->app->make('config')->set('filesystems.disks.not_enabled', ['driver' => 'local']);
        $provider->boot();
        $this->app->boot();

        $routes = $this->app->make('router')->getRoutes();

        $this->assertCount(2, $routes);
        $this->assertSame('storage.local', $routes->match(Request::create('/storage/file.txt'))->getName());
        $this->assertSame('storage.local.upload', $routes->match(Request::create('/storage/file.txt', 'PUT'))->getName());
    }

    public function testDefaultPrefixRoutesAreRegisteredOnlyAfterTheApplicationHasBooted(): void
    {
        $provider = $this->provider(['local' => []]);
        $provider->boot();

        $this->assertCount(0, $this->app->make('router')->getRoutes());

        $this->app->boot();

        $routes = $this->app->make('router')->getRoutes();
        $this->assertCount(2, $routes);
        $this->assertSame('storage.local', $routes->match(Request::create('/storage/nested/file.txt'))->getName());
        $this->assertSame('storage.local', $routes->match(Request::create('/storage/file.txt', 'HEAD'))->getName());
    }

    public function testCachedRoutesSkipRegistrationAndConflictDetection(): void
    {
        $provider = $this->provider(['first' => [], 'second' => []]);
        $this->app->instance('routes.cached', true);

        $provider->boot();
        $this->app->boot();

        $this->assertCount(0, $this->app->make('router')->getRoutes());
    }

    public function testMissingDiskConfigurationDoesNotRegisterRoutes(): void
    {
        // The disks array is required configuration in Hypervel, so it is empty here rather than absent.
        $provider = $this->provider([]);

        $provider->boot();
        $this->app->boot();

        $this->assertCount(0, $this->app->make('router')->getRoutes());
    }

    /**
     * Create a provider for an application with the given served disks.
     */
    protected function provider(array $disks): FilesystemServiceProvider
    {
        $this->app = new Application;
        $this->app->instance('env', 'testing');
        $this->app->instance('routes.cached', false);
        $this->app->instance('config', new Repository([
            'filesystems' => [
                'disks' => array_map(fn ($config) => array_merge(['driver' => 'local', 'serve' => true], $config), $disks),
            ],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);

        return new FilesystemServiceProvider($this->app);
    }
}
