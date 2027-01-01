<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Filesystem;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\LocalFilesystemAdapter;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Storage;
use Hypervel\Support\Facades\URL;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter as FlysystemLocalAdapter;

use function serialize;

#[WithConfig('filesystems.disks.local.serve', true)]
class ServeFileTest extends TestCase
{
    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        $this->afterApplicationCreated(function (): void {
            Storage::extend('served-test', function (ApplicationContract $app, array $config): LocalFilesystemAdapter {
                $adapter = new FlysystemLocalAdapter($config['root']);

                return new LocalFilesystemAdapter(new Filesystem($adapter), $adapter, $config);
            });

            Storage::put('serve-file-test.txt', 'Hello World');
            Storage::put('serve-file-test.txt?pad=x', 'Hello Question');
            Storage::put('serve-file-test%2F.txt', 'Hello Percent Escape');
            Storage::put('nested/folder/serve-file-test.txt', 'Hello Nested');
            Storage::disk('served-test')->put('serve-file-test.txt', 'Hello Custom Driver');
            Storage::disk('served-public')->put('serve-file-test.txt', 'Hello Public');
            Storage::disk('scoped-grandchild')->put('serve-file-test.txt', 'Hello Scoped Child');
            Storage::disk('scoped-owner')->put('serve-file-test.txt', 'Hello Scoped Owner');
        });

        $this->beforeApplicationDestroyed(function (): void {
            Storage::delete([
                'serve-file-test.txt',
                'serve-file-test.txt?pad=x',
                'serve-file-test%2F.txt',
                'nested/folder/serve-file-test.txt',
            ]);
            Storage::disk('served-test')->delete('serve-file-test.txt');
            Storage::disk('served-public')->delete('serve-file-test.txt');
            Storage::disk('scoped-grandchild')->delete('serve-file-test.txt');
            Storage::disk('scoped-owner')->delete('serve-file-test.txt');
        });

        parent::setUp();
    }

    /**
     * Set up the application environment.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'filesystems.disks.unserved-absent' => [
                'driver' => 'local',
                'root' => $app->storagePath('app/unserved-absent'),
                'url' => '/unserved-absent',
            ],
            'filesystems.disks.unserved-false' => [
                'driver' => 'local',
                'root' => $app->storagePath('app/unserved-false'),
                'url' => '/unserved-false',
                'serve' => false,
            ],
            'filesystems.disks.served-test' => [
                'driver' => 'served-test',
                'root' => $app->storagePath('app/served-test'),
                'url' => '/served-test',
                'serve' => true,
            ],
            'filesystems.disks.served-public' => [
                'driver' => 'local',
                'root' => $app->storagePath('app/served-public'),
                'url' => '/served-public',
                'serve' => true,
                'visibility' => 'public',
                'secret' => 'served-disk-secret',
            ],
            'filesystems.disks.served-parent' => [
                'driver' => 'local',
                'root' => $app->storagePath('app/served-parent'),
                'url' => '/served-parent',
                'serve' => true,
            ],
            'filesystems.disks.scoped-child' => [
                'driver' => 'scoped',
                'disk' => 'served-parent',
                'prefix' => 'tenants/acme',
            ],
            'filesystems.disks.scoped-grandchild' => [
                'driver' => 'scoped',
                'disk' => 'scoped-child',
                'prefix' => 'documents',
            ],
            'filesystems.disks.scoped-owner' => [
                'driver' => 'scoped',
                'disk' => 'served-parent',
                'prefix' => 'owned',
                'url' => '/scoped-owner',
                'serve' => true,
            ],
        ]);

        $config = $app->make('config');
        $disks = $config->array('filesystems.disks');
        $disks['media'] = [
            'driver' => 'scoped',
            'disk' => ['driver' => 'local', 'root' => $app->storagePath('app/served-test')],
            'prefix' => 'media',
        ];
        $disks['media.disk'] = [...$disks['served-public'], 'url' => '/media'];
        $config->set('filesystems.disks', $disks);
    }

    public function testPublicRouteUsesTheLiteralDiskNameInsteadOfAPrivateScopedBase(): void
    {
        $response = $this->get('/media/serve-file-test.txt');

        $response->assertOk();
        $this->assertSame('Hello Public', $response->streamedContent());
    }

    public function testServeConfigurationRegistersOnlyEnabledDiskRoutes(): void
    {
        $routes = Route::getRoutes();

        $this->assertNull($routes->getByName('storage.unserved-absent'));
        $this->assertNull($routes->getByName('storage.unserved-absent.upload'));
        $this->assertNull($routes->getByName('storage.unserved-false'));
        $this->assertNull($routes->getByName('storage.unserved-false.upload'));
        $this->assertNotNull($routes->getByName('storage.local'));
        $this->assertNotNull($routes->getByName('storage.local.upload'));
        $this->assertNotNull($routes->getByName('storage.served-test'));
        $this->assertNotNull($routes->getByName('storage.served-test.upload'));
    }

    public function testItCanServeAFileFromAnOptedInCustomDriver(): void
    {
        $url = URL::to(URL::temporarySignedRoute(
            'storage.served-test',
            now()->addMinute(),
            ['path' => 'serve-file-test.txt'],
            absolute: false,
        ));

        $response = $this->get($url);

        $response->assertOk();
        $this->assertSame('Hello Custom Driver', $response->streamedContent());
    }

    public function testPublicDiskServesAFileWithoutASignature(): void
    {
        $response = $this->get('/served-public/serve-file-test.txt');

        $response->assertOk();
        $this->assertSame('Hello Public', $response->streamedContent());
    }

    public function testCachedRoutesDoNotStoreTheDiskConfiguration(): void
    {
        $routes = Route::getRoutes();

        foreach (['storage.served-public', 'storage.served-public.upload'] as $name) {
            $route = $routes->getByName($name);
            $route->prepareForSerialization();

            $this->assertStringNotContainsString('served-disk-secret', serialize($route->getAction()));
        }
    }

    public function testItWill404OnAControlCharacterInThePath(): void
    {
        $response = $this->get('/served-public/serve-%00file-test.txt');

        $response->assertNotFound();
    }

    public function testItCanServeAnExistingFile(): void
    {
        $url = Storage::temporaryUrl('serve-file-test.txt', now()->addMinute());

        $response = $this->get($url);

        $this->assertSame('Hello World', $response->streamedContent());
    }

    public function testDownloadUsesTheQueryFlagInsteadOfRequestBody(): void
    {
        $url = Storage::temporaryUrl('serve-file-test.txt', now()->addMinute());

        $response = $this->json('GET', $url, ['upload' => true]);

        $response->assertOk();
        $this->assertSame('Hello World', $response->streamedContent());
    }

    public function testItWill404OnMissingFile(): void
    {
        $url = Storage::temporaryUrl('serve-missing-test.txt', now()->addMinute());

        $response = $this->get($url);

        $response->assertNotFound();
    }

    public function testItWill403OnWrongSignature(): void
    {
        $url = Storage::temporaryUrl('serve-file-test.txt', now()->addMinute());

        $url = $url . 'c';

        $response = $this->get($url);

        $response->assertForbidden();
    }

    public function testItCanServeAFileWithUriDelimitersInThePath(): void
    {
        $url = Storage::temporaryUrl('serve-file-test.txt?pad=x', now()->addMinute());

        $response = $this->get($url);

        $this->assertSame('Hello Question', $response->streamedContent());
    }

    public function testItCanServeAFileWithAnEncodedSeparatorInItsName(): void
    {
        $url = Storage::temporaryUrl('serve-file-test%2F.txt', now()->addMinute());

        $response = $this->get($url);

        $this->assertSame('Hello Percent Escape', $response->streamedContent());
    }

    public function testTemporaryUrlPreservesPathSeparatorsInNestedPaths(): void
    {
        $url = Storage::temporaryUrl('nested/folder/serve-file-test.txt', now()->addMinute());

        $this->assertStringContainsString('nested/folder/serve-file-test.txt', $url);

        $response = $this->get($url);

        $this->assertSame('Hello Nested', $response->streamedContent());
    }

    public function testNestedScopedDiskUsesTheNearestServedParentRouteAndEffectivePath(): void
    {
        $url = Storage::disk('scoped-grandchild')
            ->temporaryUrl('serve-file-test.txt', now()->addMinute());

        $this->assertStringContainsString(
            '/served-parent/tenants/acme/documents/serve-file-test.txt',
            $url,
        );

        $response = $this->get($url);

        $response->assertOk();
        $this->assertSame('Hello Scoped Child', $response->streamedContent());
    }

    public function testServedScopedDiskUsesItsOwnRouteWithoutRepeatingItsStoragePrefix(): void
    {
        $disk = Storage::disk('scoped-owner');
        $url = $disk->temporaryUrl('serve-file-test.txt', now()->addMinute());

        $this->assertSame('/served-parent/owned/serve-file-test.txt', $disk->url('serve-file-test.txt'));
        $this->assertStringContainsString('/scoped-owner/serve-file-test.txt', $url);

        $response = $this->get($url);

        $response->assertOk();
        $this->assertSame('Hello Scoped Owner', $response->streamedContent());
    }

    public function testUriDelimitersInThePathCannotHideAnExpiredUrl(): void
    {
        $url = Storage::temporaryUrl('serve-file-test.txt?pad=x', now()->subMinute());

        $response = $this->get($url);

        $response->assertForbidden();
    }

    public function testHeadRequestSendsHeadersButNoBody(): void
    {
        $url = Storage::temporaryUrl('serve-file-test.txt', now()->addMinute());

        $response = $this->head($url);

        $response->assertOk();
        $response->assertStreamed();
        $this->assertSame('', $response->streamedContent());
    }
}
