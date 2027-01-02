<?php

declare(strict_types=1);

namespace Hypervel\Tests\Image;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Image\Drivers\GdDriver;
use Hypervel\Image\ImageManager;
use Hypervel\Image\ImageServiceProvider;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function dirname;

class ImageServiceProviderTest extends TestCase
{
    protected function getPackageProviders(Application $app): array
    {
        return [ImageServiceProvider::class];
    }

    public function testMergesDefaultConfiguration(): void
    {
        $expected = require dirname(__DIR__, 2) . '/src/image/config/images.php';

        $this->assertSame($expected, $this->app->make('config')->array('images'));
    }

    public function testPublishesConfiguration(): void
    {
        $this->assertSame([
            dirname(__DIR__, 2) . '/src/image/config/images.php' => config_path('images.php'),
        ], $this->app->make(ProviderRegistrations::class)->pathsToPublish(ImageServiceProvider::class, 'image-config'));
    }

    #[RequiresPhpExtension('gd')]
    #[WithConfig('images.default', 'gd')]
    public function testCanonicalAliasSharesTheWorkerLifetimeManagerAndDriver(): void
    {
        $manager = $this->app->make('image');
        $driver = $manager->driver();

        $this->assertInstanceOf(ImageManager::class, $manager);
        $this->assertInstanceOf(GdDriver::class, $driver);
        $this->assertSame($manager, $this->app->make(ImageManager::class));
        $this->assertSame($manager, $this->app->make('image'));
        $this->assertSame($driver, $this->app->make('image')->driver());
    }
}
