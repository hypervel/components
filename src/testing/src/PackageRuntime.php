<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use Hypervel\Filesystem\Filesystem;
use RuntimeException;

use function bin2hex;
use function getmypid;
use function is_file;
use function json_encode;
use function random_bytes;
use function register_shutdown_function;

/** @internal */
final class PackageRuntime
{
    public static function temporary(): string
    {
        $path = ParallelTesting::tempDir('package-' . bin2hex(random_bytes(8)));
        if (! mkdir($path, 0700)) {
            throw new RuntimeException("Cannot create package runtime [{$path}].");
        }

        $owner = getmypid();
        register_shutdown_function(static function () use ($owner, $path): void {
            if (getmypid() === $owner) {
                (new Filesystem)->deleteDirectory($path);
            }
        });

        self::prepare($path);

        return $path;
    }

    public static function prepare(string $path): void
    {
        $files = new Filesystem;
        foreach (['app', 'bootstrap/cache', 'database', 'storage/framework/views', 'storage/logs'] as $directory) {
            $files->ensureDirectoryExists($path . '/' . $directory);
        }

        if (! is_file($path . '/composer.json')) {
            $files->replace($path . '/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR));
        }
    }
}
