<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Methods;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Filesystem\FilesystemManager;
use Hypervel\PHPStan\Methods\StorageMethodsClassReflectionExtension;
use Hypervel\PHPStan\ReturnTypes\FilesystemDiskHelper;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Support\Facades\Storage;
use Hypervel\Tests\PHPStan\Fixtures\Filesystem\ForwardingFilesystemManager;
use Hypervel\Tests\PHPStan\Fixtures\Filesystem\SelectingFilesystemManager;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\ClosureTypeFactory;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\DataProvider;

use function dirname;

class StorageMethodsClassReflectionExtensionTest extends PHPStanTestCase
{
    /**
     * @param class-string<FilesystemManager> $managerClass
     */
    #[DataProvider('managerProvider')]
    public function testFacadeCallsUseTheDefaultDiskTypeWhenForwardingIsKnown(string $managerClass, string $driver, string $returnType): void
    {
        $app = new Container;
        $app->instance('config', new Repository(['filesystems' => [
            'default' => $driver,
            'disks' => [$driver => ['driver' => $driver]],
        ]]));
        $app->instance('filesystem', new $managerClass($app));

        $reflectionProvider = $this->createReflectionProvider();
        $runtimeInputs = self::getContainer()->getByType(RuntimeInputs::class);
        $diskHelper = new FilesystemDiskHelper($reflectionProvider, self::getContainer()->getByType(ClosureTypeFactory::class), $runtimeInputs);
        $diskHelper->setContainer($app);

        $method = (new StorageMethodsClassReflectionExtension($reflectionProvider, $diskHelper, $runtimeInputs))
            ->getMethod($reflectionProvider->getClass(Storage::class), 'assertExists');

        $this->assertSame($returnType, $method->getVariants()[0]->getReturnType()->describe(VerbosityLevel::precise()));
    }

    /** @return iterable<string, array{class-string<FilesystemManager>, string, string}> */
    public static function managerProvider(): iterable
    {
        // The pooled default disk's own assertExists() returns that disk.
        yield 'stock manager' => [FilesystemManager::class, 's3', 'Hypervel\Filesystem\ClientPooledFilesystem'];
        yield 'unpooled FTP' => [UnpooledFilesystemManager::class, 'ftp', 'Hypervel\Filesystem\FilesystemAdapter'];

        // A manager whose disk() or __call() is overridden may not reach the default disk, so the
        // manager's declared mixins apply.
        yield 'overridden disk()' => [SelectingFilesystemManager::class, 's3', 'Hypervel\Filesystem\FilesystemAdapter'];
        yield 'overridden __call()' => [ForwardingFilesystemManager::class, 's3', 'Hypervel\Filesystem\FilesystemAdapter'];
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-tests.neon'];
    }
}

class UnpooledFilesystemManager extends FilesystemManager
{
    protected array $poolableDrivers = [];
}
