<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules\Concerns;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Testing\ParallelTesting;
use Symfony\Component\Filesystem\Path;

use function dirname;
use function json_encode;

/**
 * Sets up a temporary vendor directory and PackageManifest for module sync and discovery tests.
 */
trait CreatesTemporaryManifest
{
    protected Filesystem $files;

    protected string $manifestTempPath;

    /**
     * Prepare an isolated temporary vendor directory and register cleanup.
     */
    protected function setUpTemporaryManifest(): void
    {
        $this->files = new Filesystem;
        $this->manifestTempPath = ParallelTesting::tempDir(class_basename(static::class));
        $this->files->deleteDirectory($this->manifestTempPath);
        $this->files->ensureDirectoryExists("{$this->manifestTempPath}/vendor/composer");
        $this->files->ensureDirectoryExists("{$this->manifestTempPath}/bootstrap/cache");

        $files = $this->files;
        $tempPath = $this->manifestTempPath;
        $modulesPath = $this->app->basePath('modules');

        $this->beforeApplicationDestroyed(static function () use ($files, $tempPath, $modulesPath): void {
            $files->deleteDirectory($tempPath);
            $files->deleteDirectory($modulesPath);
        });
    }

    /**
     * Write a module composer.json file.
     *
     * @param array<string, mixed> $data
     */
    protected function writeModuleComposer(string $path, array $data): void
    {
        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->put(
            $path,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Write Composer's installed.json in the temporary vendor directory.
     *
     * @param list<array<string, mixed>> $packages
     */
    protected function writeInstalledJson(array $packages): void
    {
        $this->files->put(
            "{$this->manifestTempPath}/vendor/composer/installed.json",
            json_encode(['packages' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Create a PackageManifest backed by the temporary vendor directory.
     *
     * @param list<array<string, mixed>> $installedPackages
     */
    protected function createTemporaryManifest(array $installedPackages, bool $build = true): PackageManifest
    {
        $this->writeInstalledJson($installedPackages);

        $manifest = new PackageManifest(
            $this->files,
            $this->app->basePath(),
            "{$this->manifestTempPath}/bootstrap/cache/packages.php",
        );
        $manifest->vendorPath = "{$this->manifestTempPath}/vendor";

        if ($build) {
            $manifest->build();
        }

        return $manifest;
    }

    /**
     * Compute a relative path from the temporary vendor/composer directory to a target path.
     */
    protected function relativeInstallPath(string $target): string
    {
        return Path::makeRelative($target, "{$this->manifestTempPath}/vendor/composer");
    }
}
