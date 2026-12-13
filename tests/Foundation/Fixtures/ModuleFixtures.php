<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures;

use Hypervel\Foundation\PackageManifest;
use Hypervel\Support\Json;
use Hypervel\Support\Modules\ModuleRegistry;

use function dirname;
use function in_array;

class ModuleFixtures
{
    /**
     * Build a registry of the fixture modules in tests/Foundation/Fixtures/modules.
     *
     * @param list<string> $modules
     * @param list<string> $disabled
     * @param list<string> $vendor the modules to treat as installed from a package repository
     */
    public static function registry(array $modules = ['blog', 'billing', 'reports'], array $disabled = [], array $vendor = []): ModuleRegistry
    {
        $manifest = [];

        foreach ($modules as $name) {
            $package = Json::decode(file_get_contents(static::path($name, 'composer.json')));

            $manifest[$package['name']] = [
                ...($package['extra']['hypervel'] ?? []),
                'version' => $package['version'],
                'module' => PackageManifest::moduleMetadata([
                    ...$package,
                    'install-path' => '../../tests/Foundation/Fixtures/modules/' . $name,
                    'dist' => ['type' => in_array($name, $vendor, true) ? 'zip' : 'path'],
                ]),
            ];
        }

        return new ModuleRegistry($manifest, dirname(__DIR__, 3) . '/vendor', $disabled);
    }

    /**
     * Get the path to a fixture module, or to a path inside it.
     */
    public static function path(string $name, string $path = ''): string
    {
        return __DIR__ . '/modules/' . $name . ($path === '' ? '' : '/' . $path);
    }
}
