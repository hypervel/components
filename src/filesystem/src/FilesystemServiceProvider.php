<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Hypervel\Http\Request;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\ServiceProvider;
use InvalidArgumentException;
use SensitiveParameter;

use function array_filter;
use function mb_strlen;
use function parse_url;
use function strcmp;
use function trim;
use function uasort;

class FilesystemServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the filesystem.
     */
    public function boot(): void
    {
        $this->serveFiles();
    }

    /**
     * Register the service provider.
     */
    public function register(): void
    {
        $this->registerNativeFilesystem();
        $this->registerFlysystem();
    }

    /**
     * Register the native filesystem implementation.
     */
    protected function registerNativeFilesystem(): void
    {
        $this->app->singleton('files', fn () => new Filesystem);
    }

    /**
     * Register the driver based filesystem.
     */
    protected function registerFlysystem(): void
    {
        $this->registerManager();

        $this->app->singleton('filesystem.disk', fn ($app) => $app->make('filesystem')->disk($this->getDefaultDriver()));
    }

    /**
     * Register the filesystem manager.
     */
    protected function registerManager(): void
    {
        $this->app->singleton('filesystem', fn ($app) => new FilesystemManager($app));
    }

    /**
     * Register protected file serving.
     *
     * @throws InvalidArgumentException
     */
    protected function serveFiles(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        $disks = array_filter(
            $this->app->make('config')->array('filesystems.disks'),
            $this->shouldServeFiles(...),
        );

        $served = [];

        foreach ($disks as $disk => $config) {
            $uri = $this->serveFilesUri($config);

            if (isset($served[$uri])) {
                throw new InvalidArgumentException(
                    "The [{$disk}] disk conflicts with the [{$served[$uri]}] disk at [{$uri}]. Each served disk must have a unique URL."
                );
            }

            $served[$uri] = $disk;
        }

        uasort($disks, $this->uriComparator(...));

        foreach ($disks as $disk => $config) {
            $disk = (string) $disk;
            $uri = $this->serveFilesUri($config);
            $visibility = $config['visibility'] ?? 'private';

            // Unlike upstream, the route closures capture only what they use. The route
            // cache stores every captured value, and a disk's config holds its credentials.
            $this->app->booted(function ($app) use ($disk, $uri, $visibility): void {
                $isProduction = $app->isProduction();

                Route::get($uri . '/{path}', function (Request $request, string $path) use ($disk, $visibility, $isProduction) {
                    return (new ServeFile(
                        $disk,
                        $visibility,
                        $isProduction
                    ))($request, $path);
                })->where('path', '.*')->name('storage.' . $disk);

                Route::put($uri . '/{path}', function (Request $request, string $path) use ($disk, $isProduction) {
                    return (new ReceiveFile(
                        $disk,
                        $isProduction
                    ))($request, $path);
                })->where('path', '.*')->name('storage.' . $disk . '.upload');
            });
        }
    }

    /**
     * Determine if the disk is serveable.
     *
     * @param array<string, mixed> $config
     */
    protected function shouldServeFiles(#[SensitiveParameter] array $config): bool
    {
        return ($config['serve'] ?? false) === true;
    }

    /**
     * Compare disk configurations by descending URI length, then lexicographically.
     *
     * @param array<string, mixed> $firstConfig
     * @param array<string, mixed> $secondConfig
     */
    protected function uriComparator(#[SensitiveParameter] array $firstConfig, #[SensitiveParameter] array $secondConfig): int
    {
        $firstUri = $this->serveFilesUri($firstConfig);
        $secondUri = $this->serveFilesUri($secondConfig);

        return (mb_strlen($secondUri) - mb_strlen($firstUri)) ?: strcmp($firstUri, $secondUri);
    }

    /**
     * Get the serving URI from the disk URL path, defaulting to /storage.
     *
     * @param array<string, mixed> $config
     */
    protected function serveFilesUri(#[SensitiveParameter] array $config): string
    {
        // @phpstan-ignore argument.type (a disk URL that cannot be parsed fails here)
        return '/' . trim(parse_url($config['url'] ?? '/storage', PHP_URL_PATH) ?? '', '/');
    }

    /**
     * Get the default file driver.
     */
    protected function getDefaultDriver(): string
    {
        return $this->app->make('config')->string('filesystems.default');
    }
}
