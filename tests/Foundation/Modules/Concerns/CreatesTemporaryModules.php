<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Modules\Concerns;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use Hypervel\Testing\ParallelTesting;

use function json_encode;

/**
 * Gives tests that write into a module one they can change, in a temporary directory.
 */
trait CreatesTemporaryModules
{
    /**
     * Create an empty local module and make it the application's only installed module.
     */
    protected function createTemporaryModule(string $name = 'shop'): Module
    {
        $files = new Filesystem;
        $basePath = ParallelTesting::tempDir(class_basename(static::class) . 'Modules');

        $files->deleteDirectory($basePath);
        $files->ensureDirectoryExists("{$basePath}/vendor/composer");
        $files->ensureDirectoryExists("{$basePath}/modules/{$name}");

        $this->beforeApplicationDestroyed(static fn () => $files->deleteDirectory($basePath));

        $namespace = 'Modules\\' . Str::studly($name) . '\\';

        $package = [
            'name' => "modules/{$name}",
            'type' => Module::PACKAGE_TYPE,
            'version' => '1.0.0',
            'autoload' => ['psr-4' => [
                $namespace => 'src/',
                $namespace . 'Database\Factories\\' => 'database/factories/',
                $namespace . 'Database\Seeders\\' => 'database/seeders/',
                $namespace . 'Tests\\' => 'tests/',
            ]],
        ];

        $files->put(
            "{$basePath}/modules/{$name}/composer.json",
            json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );

        $registry = new ModuleRegistry([
            $package['name'] => [
                'version' => $package['version'],
                'module' => PackageManifest::moduleMetadata([
                    ...$package,
                    'install-path' => "../../modules/{$name}",
                    'dist' => ['type' => 'path'],
                ]),
            ],
        ], "{$basePath}/vendor");

        $this->app->instance(ModuleRegistry::class, $registry);

        return $registry->findOrFail($name);
    }
}
