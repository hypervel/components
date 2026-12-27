<?php

declare(strict_types=1);

namespace Hypervel\Tests\Image;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Contracts\Filesystem\Filesystem as FilesystemContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Image\Driver;
use Hypervel\Contracts\Image\Transformation;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application as FoundationApplication;
use Hypervel\Http\Client\Factory as HttpFactory;
use Hypervel\Http\Client\RequestException;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Drivers\InterventionDriver;
use Hypervel\Image\Image;
use Hypervel\Image\ImageException;
use Hypervel\Image\ImageManager;
use Hypervel\Image\ImagePipeline;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use TypeError;
use WeakReference;

use function base64_encode;
use function fclose;
use function file_get_contents;
use function ftell;
use function fwrite;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function rewind;

class ImageManagerTest extends TestCase
{
    use VerifiesDoubles;

    public function testDefaultDriverReturnsConfiguredValue(): void
    {
        $app = $this->makeApp(['images.default' => 'imagick']);

        $manager = new ImageManager($app);

        $this->assertSame('imagick', $manager->getDefaultDriver());
    }

    // REMOVED: The default driver is required configuration, not a source fallback.

    #[RequiresPhpExtension('gd')]
    public function testBundledDriversUseTheConfiguredPixelLimitAndNullDisablesIt(): void
    {
        $contents = UploadedFile::fake()->image('test.jpg', 100, 100)->getContent();

        $unlimited = new ImageManager($this->makeApp(['images' => ['default' => 'gd', 'max_pixels' => null]]));
        $this->assertSame([100, 100], $unlimited->driver()->dimensions($contents));

        $limited = new ImageManager($this->makeApp(['images' => ['default' => 'gd', 'max_pixels' => 9_999]]));

        $this->expectException(ImageException::class);
        $this->expectExceptionMessageIs('The image is larger than the limit of [9999] pixels.');

        $limited->driver()->dimensions($contents);
    }

    public function testExtendRegistersCustomDriver(): void
    {
        $app = $this->makeApp(['images.default' => 'custom']);

        $mockDriver = new ImageManagerTestDriverStub;

        $manager = new ImageManager($app);
        $manager->extend('custom', function ($app) use ($mockDriver) {
            return $mockDriver;
        });

        $this->assertSame($mockDriver, $manager->driver('custom'));
    }

    public function testDriverCachesResolvedInstances(): void
    {
        $app = $this->makeApp([]);

        $mockDriver = new ImageManagerTestDriverStub;

        $manager = new ImageManager($app);
        $manager->extend('custom', function () use ($mockDriver) {
            return $mockDriver;
        });

        $first = $manager->driver('custom');
        $second = $manager->driver('custom');

        $this->assertSame($first, $second);
    }

    public function testThrowsForUnsupportedDriver(): void
    {
        $app = $this->makeApp([]);

        $manager = new ImageManager($app);

        $this->expectExceptionObject(new InvalidArgumentException('Image driver [nonexistent] is not supported.'));

        $manager->driver('nonexistent');
    }

    public function testThrowsForADriverNameWithoutACreatorMethod(): void
    {
        $manager = new ImageManager($this->makeApp([]));

        $this->expectExceptionObject(new InvalidArgumentException('Image driver [-] is not supported.'));

        $manager->driver('-');
    }

    public function testCustomDriverExceptionPropagatesUnchanged(): void
    {
        $creatorException = new InvalidArgumentException('Unable to create the custom image driver.');
        $manager = new ImageManager($this->makeApp([]));
        $manager->extend('custom', static function () use ($creatorException): never {
            throw $creatorException;
        });

        try {
            $manager->driver('custom');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($creatorException, $exception);

            return;
        }

        $this->fail('InvalidArgumentException was not thrown.');
    }

    public function testCustomDriverMustReturnADriver(): void
    {
        $manager = new ImageManager($this->makeApp([]));
        $manager->extend('custom', static fn (): object => new class {
        });

        $this->expectException(TypeError::class);
        $this->expectExceptionMessageIsOrContains('must be of type Hypervel\Contracts\Image\Driver');

        $manager->driver('custom');
    }

    public function testCustomDriverRequirementsAreCheckedBeforeRegistrationAndCaching(): void
    {
        $requirementsException = new ImageException('The custom image dependency is missing.');
        $driver = new class($requirementsException) implements Driver {
            public array $handlers = [];

            /**
             * Create a driver with an unavailable dependency.
             */
            public function __construct(private ImageException $exception)
            {
            }

            /**
             * Check the driver dependencies.
             */
            public function ensureRequirementsAreMet(): never
            {
                throw $this->exception;
            }

            /**
             * Process the image contents.
             */
            public function process(string $contents, ImagePipeline $pipeline): string
            {
                return $contents;
            }

            /**
             * Get the image dimensions.
             */
            public function dimensions(string $contents): array
            {
                return [0, 0];
            }

            /**
             * Get the dominant image color.
             */
            public function dominantColor(string $contents): string
            {
                return '#000000';
            }

            /**
             * Register a custom transformation handler.
             */
            public function transformUsing(string $transformation, callable $callback): static
            {
                $this->handlers[$transformation] = $callback;

                return $this;
            }
        };
        $attempts = 0;
        $manager = new ImageManager($this->makeApp([]));
        $manager->extend('custom', static function () use ($driver, &$attempts): Driver {
            ++$attempts;

            return $driver;
        });
        $transformation = new readonly class implements Transformation {
        };
        $manager->transformUsing('custom', $transformation::class, static fn (): null => null);

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $manager->driver('custom');
                $this->fail('ImageException was not thrown.');
            } catch (ImageException $exception) {
                $this->assertSame($requirementsException, $exception);
            }
        }

        $this->assertSame(2, $attempts);
        $this->assertSame([], $driver->handlers);
    }

    public function testFromBytesReturnsImageWithContents(): void
    {
        $app = $this->makeApp([]);
        $manager = new ImageManager($app);

        $contents = $this->fakeImageContents();
        $image = $manager->fromBytes($contents);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($contents, $image->toBytes());
    }

    public function testFromPathReturnsImageFromFilePath(): void
    {
        $file = UploadedFile::fake()->image('test.jpg', 100, 100);
        $path = $file->getRealPath();

        $app = $this->makeApp([]);
        $app->instance(Filesystem::class, new Filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromPath($path);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertNotEmpty($image->toBytes());
    }

    public function testFromPathIsLazy(): void
    {
        $app = $this->makeApp([]);
        $filesystem = Double::for(Filesystem::class)->strict();
        $filesystem->expects('get')->never();
        $app->bind(Filesystem::class, fn (): Filesystem => $filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromPath('/some/path.jpg');

        $this->assertInstanceOf(Image::class, $image);
        $this->assertFalse($app->resolved(Filesystem::class));
    }

    public function testFromStorageReturnsImageFromStorageDiskPath(): void
    {
        $contents = $this->fakeImageContents();

        $disk = Double::for(FilesystemContract::class)->strict();
        $disk->expects('get')
            ->with('images/avatar.jpg')
            ->returns($contents);

        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')
            ->with('public')
            ->returns($disk);

        $app = $this->makeApp([]);
        $app->instance(FilesystemFactory::class, $filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromStorage('images/avatar.jpg', 'public');

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($contents, $image->toBytes());
    }

    public function testFromStorageAcceptsBackedEnumDisk(): void
    {
        $contents = $this->fakeImageContents();

        $disk = Double::for(FilesystemContract::class)->strict();
        $disk->expects('get')
            ->with('images/avatar.jpg')
            ->returns($contents);

        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')
            ->with(ImageDiskStub::Public)
            ->returns($disk);

        $app = $this->makeApp([]);
        $app->instance(FilesystemFactory::class, $filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromStorage('images/avatar.jpg', ImageDiskStub::Public);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($contents, $image->toBytes());
    }

    public function testFromStorageAcceptsUnitEnumDisk(): void
    {
        $contents = $this->fakeImageContents();

        $disk = Double::for(FilesystemContract::class)->strict();
        $disk->expects('get')
            ->with('images/avatar.jpg')
            ->returns($contents);

        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')
            ->with(ImageUnitDiskStub::public)
            ->returns($disk);

        $app = $this->makeApp([]);
        $app->instance(FilesystemFactory::class, $filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromStorage('images/avatar.jpg', ImageUnitDiskStub::public);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($contents, $image->toBytes());
    }

    public function testFromStorageReportsAMissingPath(): void
    {
        $disk = Double::for(FilesystemContract::class)->strict();
        $disk->expects('get')->with('images/missing.jpg')->returns(null);

        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')->with('public')->returns($disk);

        $app = $this->makeApp([]);
        $app->instance(FilesystemFactory::class, $filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromStorage('images/missing.jpg', 'public');

        $this->expectException(ImageException::class);
        $this->expectExceptionMessageIs('Unable to read image from path [images/missing.jpg].');

        $image->toBytes();
    }

    public function testFromStorageIsLazy(): void
    {
        $app = $this->makeApp([]);
        $filesystem = Double::for(FilesystemFactory::class)->strict();
        $filesystem->expects('disk')->never();
        $app->bind(FilesystemFactory::class, fn (): FilesystemFactory => $filesystem);

        $manager = new ImageManager($app);
        $image = $manager->fromStorage('images/avatar.jpg', 'public');

        $this->assertInstanceOf(Image::class, $image);
        $this->assertFalse($app->resolved(FilesystemFactory::class));
    }

    public function testFromStreamReturnsImage(): void
    {
        $contents = $this->fakeImageContents();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $app = $this->makeApp([]);
            $manager = new ImageManager($app);
            $image = $manager->fromStream($stream);

            $this->assertInstanceOf(Image::class, $image);
            $this->assertSame($contents, $image->toBytes());
        } finally {
            fclose($stream);
        }
    }

    public function testFromStreamIsLazy(): void
    {
        $contents = $this->fakeImageContents();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $app = $this->makeApp([]);
            $manager = new ImageManager($app);
            $image = $manager->fromStream($stream);

            $this->assertInstanceOf(Image::class, $image);
            $this->assertSame(0, ftell($stream));
        } finally {
            fclose($stream);
        }
    }

    public function testFromStreamContentsAreOnlyReadOnce(): void
    {
        $contents = $this->fakeImageContents();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $app = $this->makeApp([]);
            $manager = new ImageManager($app);
            $image = $manager->fromStream($stream);

            $this->assertSame($contents, $image->toBytes());
            $this->assertSame($contents, $image->toBytes());
            $this->assertSame([100, 100], $image->dimensions());
        } finally {
            fclose($stream);
        }
    }

    public function testFromStreamContentsAreSharedBetweenClones(): void
    {
        $contents = $this->fakeImageContents();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        try {
            $app = $this->makeApp([]);
            $manager = new ImageManager($app);
            $image = $manager->fromStream($stream);

            $first = $image->usingGd();
            $second = $image->usingImagick();

            $this->assertSame($contents, $first->toBytes());
            $this->assertSame($contents, $second->toBytes());
        } finally {
            fclose($stream);
        }
    }

    public function testLazyContentsAreNotSharedBetweenDifferentImages(): void
    {
        $app = $this->makeApp([]);
        $manager = new ImageManager($app);

        $first = $manager->fromBase64(base64_encode('first'));
        $second = $manager->fromBase64(base64_encode('second'));

        $this->assertSame('first', $first->toBytes());
        $this->assertSame('second', $second->toBytes());
        $this->assertSame('first', $first->toBytes());
    }

    public function testLazyImagesAreFreedWithoutWaitingForTheGarbageCollector(): void
    {
        $app = $this->makeApp([]);
        $manager = new ImageManager($app);

        $garbageCollectionEnabled = gc_enabled();
        gc_disable();

        try {
            $image = $manager->fromBase64(base64_encode('contents'));
            $this->assertSame('contents', $image->toBytes());

            $reference = WeakReference::create($image);
            unset($image);

            $this->assertNull($reference->get());
        } finally {
            if ($garbageCollectionEnabled) {
                gc_enable();
            }
        }
    }

    public function testFromUrlIsOnlyFetchedOnce(): void
    {
        $contents = $this->fakeImageContents();

        $http = new HttpFactory;
        $http->fake([
            'https://example.com/photo.jpg' => HttpFactory::response($contents, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $app = $this->makeApp([]);
        $app->instance(HttpFactory::class, $http);

        $manager = new ImageManager($app);
        $image = $manager->fromUrl('https://example.com/photo.jpg');
        $first = $image->using('first');
        $second = $image->using('second');

        $this->assertSame($contents, $image->toBytes());
        $this->assertSame($contents, $image->toBytes());
        $this->assertSame([100, 100], $image->dimensions());
        $this->assertSame($contents, $first->toBytes());
        $this->assertSame($contents, $second->toBytes());

        $http->assertSentCount(1);
    }

    public function testFromStreamThrowsForInvalidData(): void
    {
        $stream = fopen('php://memory', 'r+');

        $app = $this->makeApp([]);
        $manager = new ImageManager($app);

        $this->expectExceptionObject(new ImageException('Invalid stream image data.'));

        try {
            $manager->fromStream($stream)->toBytes();
        } finally {
            fclose($stream);
        }
    }

    public function testFromStreamAcceptsTheNonEmptyStringZero(): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, '0');
        rewind($stream);

        try {
            $manager = new ImageManager($this->makeApp([]));

            $this->assertSame('0', $manager->fromStream($stream)->toBytes());
        } finally {
            fclose($stream);
        }
    }

    public function testFromUploadReturnsImageFromUploadedFile(): void
    {
        $file = UploadedFile::fake()->image('avatar.jpg', 100, 100);

        $app = $this->makeApp([]);
        $manager = new ImageManager($app);
        $image = $manager->fromUpload($file);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertStringEqualsFile($file->getRealPath(), $image->toBytes());
        $this->assertSame($file, $image->file());
    }

    public function testFromUrlReturnsImage(): void
    {
        $contents = $this->fakeImageContents();

        $http = new HttpFactory;
        $http->fake([
            'https://example.com/photo.jpg' => function ($request, array $options) use ($contents) {
                $this->assertSame([TelescopeTag::Image], $options['telescope_tags']);

                return HttpFactory::response($contents, 200, ['Content-Type' => 'image/jpeg']);
            },
        ]);

        $app = $this->makeApp([]);
        $app->instance(HttpFactory::class, $http);

        $manager = new ImageManager($app);
        $image = $manager->fromUrl('https://example.com/photo.jpg');

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($contents, $image->toBytes());
    }

    #[DataProvider('httpErrorStatusProvider')]
    public function testFromUrlThrowsForUnsuccessfulResponse(int $status): void
    {
        $http = new HttpFactory;
        $http->fake([
            'https://example.com/missing.jpg' => HttpFactory::response('not found', $status),
        ]);

        $app = $this->makeApp([]);
        $app->instance(HttpFactory::class, $http);

        $manager = new ImageManager($app);
        $image = $manager->fromUrl('https://example.com/missing.jpg');

        $this->assertInstanceOf(Image::class, $image);

        $this->expectException(RequestException::class);
        $this->expectExceptionCode($status);

        $image->toBytes();
    }

    public static function httpErrorStatusProvider(): array
    {
        return [[404], [500]];
    }

    public function testFromUrlIsLazy(): void
    {
        $app = $this->makeApp([]);
        $http = new HttpFactory;
        $http->fake();
        $app->bind(HttpFactory::class, fn (): HttpFactory => $http);

        $manager = new ImageManager($app);
        $image = $manager->fromUrl('https://example.com/photo.jpg');

        $this->assertInstanceOf(Image::class, $image);
        $this->assertFalse($app->resolved(HttpFactory::class));
        $http->assertNothingSent();
    }

    public function testFromBase64ReturnsImage(): void
    {
        $contents = $this->fakeImageContents();
        $base64 = base64_encode($contents);

        $app = $this->makeApp([]);
        $manager = new ImageManager($app);

        $image = $manager->fromBase64($base64);

        $this->assertInstanceOf(Image::class, $image);
        $this->assertSame($contents, $image->toBytes());
    }

    public function testFromBase64ThrowsForInvalidData(): void
    {
        $app = $this->makeApp([]);
        $manager = new ImageManager($app);

        $this->expectExceptionObject(new ImageException('Invalid base64 image data.'));

        $manager->fromBase64('!!!not-base64!!!')->toBytes();
    }

    public function testFromBase64ThrowsForEmptyData(): void
    {
        $manager = new ImageManager($this->makeApp([]));

        $this->expectExceptionObject(new ImageException('Invalid base64 image data.'));

        $manager->fromBase64('')->toBytes();
    }

    public function testFromBase64AcceptsTheNonEmptyStringZero(): void
    {
        $manager = new ImageManager($this->makeApp([]));

        $this->assertSame('0', $manager->fromBase64(base64_encode('0'))->toBytes());
    }

    public function testExtendOverwritesPreviousRegistration(): void
    {
        $app = $this->makeApp([]);

        $firstDriver = new ImageManagerTestDriverStub;
        $secondDriver = new ImageManagerTestDriverStub;

        $manager = new ImageManager($app);
        $manager->extend('custom', fn () => $firstDriver);
        $manager->extend('custom', fn () => $secondDriver);

        $this->assertSame($secondDriver, $manager->driver('custom'));
    }

    public function testDriverCachesSeparatelyByName(): void
    {
        $app = $this->makeApp([]);

        $driver1 = new ImageManagerTestDriverStub;
        $driver2 = new ImageManagerTestDriverStub;

        $manager = new ImageManager($app);
        $manager->extend('one', fn () => $driver1);
        $manager->extend('two', fn () => $driver2);

        $this->assertSame($driver1, $manager->driver('one'));
        $this->assertSame($driver2, $manager->driver('two'));
        $this->assertNotSame($manager->driver('one'), $manager->driver('two'));
    }

    public function testCustomBackendProcessesWithoutInterventionInheritance(): void
    {
        $container = new Container;
        $container->instance('config', new Repository(['images.default' => 'custom']));
        $driver = Double::for(Driver::class)->strict();
        $driver->expects('process')
            ->with(
                'source image',
                Argument::satisfies(static fn (ImagePipeline $pipeline): bool => $pipeline->output->format === 'png'),
            )
            ->returns('custom image');

        $manager = new ImageManager($container);
        $manager->extend('custom', static fn (): Driver => $driver);
        $container->instance('image', $manager);
        Container::setInstance($container);

        try {
            $this->assertSame('custom image', $manager->fromBytes('source image')->toPng()->toBytes());
            $this->assertNotInstanceOf(InterventionDriver::class, $manager->driver());
        } finally {
            Container::setInstance(null);
        }
    }

    public function testTransformUsingAppliesHandlersToNewDriverInstances(): void
    {
        $app = $this->makeApp([]);
        $driver = new class implements Driver {
            public array $handlers = [];

            public function process(string $contents, ImagePipeline $pipeline): string
            {
                return $contents;
            }

            public function dominantColor(string $contents): string
            {
                return '#000000';
            }

            public function dimensions(string $contents): array
            {
                return [0, 0];
            }

            public function transformUsing(string $transformation, callable $callback): static
            {
                $this->handlers[$transformation] = $callback;

                return $this;
            }
        };
        $transformation = new readonly class implements Transformation {
        };
        $callback = fn () => null;

        $manager = new ImageManager($app);
        $manager->extend('custom', fn () => $driver);
        $manager->transformUsing('custom', $transformation::class, $callback);

        $this->assertSame($callback, $manager->driver('custom')->handlers[$transformation::class]);
    }

    public function testTransformUsingAppliesHandlersToResolvedDriverInstances(): void
    {
        $app = $this->makeApp([]);
        $driver = new class implements Driver {
            public array $handlers = [];

            public function process(string $contents, ImagePipeline $pipeline): string
            {
                return $contents;
            }

            public function dominantColor(string $contents): string
            {
                return '#000000';
            }

            public function dimensions(string $contents): array
            {
                return [0, 0];
            }

            public function transformUsing(string $transformation, callable $callback): static
            {
                $this->handlers[$transformation] = $callback;

                return $this;
            }
        };
        $transformation = new readonly class implements Transformation {
        };
        $callback = fn () => null;

        $manager = new ImageManager($app);
        $manager->extend('custom', fn () => $driver);
        $manager->driver('custom');
        $manager->transformUsing('custom', $transformation::class, $callback);

        $this->assertSame($callback, $driver->handlers[$transformation::class]);
    }

    protected function fakeImageContents(): string
    {
        $file = UploadedFile::fake()->image('test.jpg', 100, 100);

        return file_get_contents($file->getRealPath());
    }

    protected function makeApp(array $config): Application
    {
        $app = new FoundationApplication;
        $app->instance('config', new Repository($config));

        return $app;
    }
}

enum ImageDiskStub: string
{
    case Public = 'public';
}

enum ImageUnitDiskStub
{
    case public;
}

class ImageManagerTestDriverStub implements Driver
{
    /**
     * Process the image contents.
     */
    public function process(string $contents, ImagePipeline $pipeline): string
    {
        return $contents;
    }

    /**
     * Get the dominant image color.
     */
    public function dominantColor(string $contents): string
    {
        return '#000000';
    }

    /**
     * Get the image dimensions.
     */
    public function dimensions(string $contents): array
    {
        return [0, 0];
    }

    /**
     * Register a custom transformation handler.
     */
    public function transformUsing(string $transformation, callable $callback): static
    {
        return $this;
    }
}
