<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Hypervel\Console\Command;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\EnvironmentDetector;
use Hypervel\Routing\RouteCollection;
use LogicException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

use function Hypervel\Support\artisan_binary;
use function intval;
use function is_array;
use function is_string;
use function serialize;
use function str_replace;
use function sys_get_temp_dir;
use function unserialize;
use function var_export;

class RouteCacheCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'route:cache
                {--dump-to= : Internal option used to dump fresh compiled routes to a temporary file}';

    /**
     * The console command description.
     */
    protected string $description = 'Create a route cache file for faster route registration';

    /**
     * Create a new route cache command instance.
     */
    public function __construct(
        protected Filesystem $files,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * Uses a subprocess to build the route cache from source without
     * disturbing either the existing cache or process-global state in the
     * parent process.
     */
    public function handle(): int
    {
        $environment = EnvironmentDetector::ensureStartupEnvironment($this->input);

        // Subprocess branch: invoked internally via --dump-to, not by the user.
        // The app booted against a guaranteed-unused cache path, so the router
        // holds a live RouteCollection loaded from source route definitions.
        if (is_string($dumpPath = $this->option('dump-to')) && $dumpPath !== '') {
            $routes = $this->hypervel->make('router')->getRoutes();

            if (! $routes instanceof RouteCollection) {
                throw new LogicException('Fresh route dump expected a live RouteCollection.');
            }

            $this->files->replace($dumpPath, serialize($this->buildCachePayload($routes)));

            return self::SUCCESS;
        }

        $compiled = $this->getFreshCompiledRoutesFromSubprocess($environment);

        if (($compiled['attributes'] ?? []) === []) {
            $this->components->error("Your application doesn't have any routes.");

            return self::FAILURE;
        }

        $cachePath = $this->hypervel->getCachedRoutesPath();
        $contents = $this->buildRouteCacheFile($compiled);
        $mode = null;

        if ($this->files->exists($cachePath)) {
            $permissions = $this->files->chmod($cachePath);

            if (! is_string($permissions)) {
                throw new RuntimeException("Unable to determine permissions for [{$cachePath}].");
            }

            $mode = intval($permissions, 8);
        }

        $this->files->replace($cachePath, $contents, $mode);

        $this->components->info('Routes cached successfully.');

        return self::SUCCESS;
    }

    /**
     * Build the cache payload by preparing routes for serialization in-place.
     *
     * This method only runs inside the isolated cache subprocess, so it is safe
     * to mutate the live route objects while compiling the payload.
     *
     * @return array<string, mixed>
     */
    protected function buildCachePayload(RouteCollection $routes): array
    {
        foreach ($routes->getRoutes() as $route) {
            $route->prepareForSerialization();
        }

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();

        return $routes->compile();
    }

    /**
     * Get a fresh compiled routes payload from an isolated child process.
     *
     * @return array<string, mixed>
     */
    protected function getFreshCompiledRoutesFromSubprocess(?string $environment): array
    {
        $dumpPath = @tempnam(sys_get_temp_dir(), 'hypervel-routes-');
        $buildPath = null;
        $exception = null;

        try {
            if ($dumpPath === false) {
                throw new LogicException('Unable to create a temporary file for the route cache dump.');
            }

            $buildPath = $dumpPath . '.cache';

            if ($this->files->exists($buildPath)) {
                throw new LogicException("The alternate cache path [{$buildPath}] already exists.");
            }

            $arguments = [
                PHP_BINARY,
                artisan_binary(),
                'route:cache',
                '--dump-to=' . $dumpPath,
            ];

            if ($environment !== null) {
                $arguments[] = '--env=' . $environment;
            }

            $process = new Process(
                $arguments,
                $this->hypervel->projectPath(),
                ['APP_ROUTES_CACHE' => $buildPath] + EnvironmentDetector::freshCommandEnvironment($this->hypervel),
            );

            $process->setTimeout(null);
            $process->mustRun();

            $serialized = $this->files->get($dumpPath);

            if ($serialized === '') {
                throw new LogicException('The route cache subprocess returned an empty payload.');
            }

            $compiled = @unserialize($serialized);

            if (! is_array($compiled)) {
                throw new LogicException('The route cache subprocess returned an invalid payload.');
            }

            return $compiled;
        } catch (Throwable $throwable) {
            $exception = $throwable;

            throw $throwable;
        } finally {
            $failure = $exception;

            foreach ([$dumpPath, $buildPath] as $path) {
                if (! is_string($path)) {
                    continue;
                }

                try {
                    if (! $this->files->delete($path) && $this->files->exists($path)) {
                        throw new RuntimeException("Unable to delete the temporary route cache file [{$path}].");
                    }
                } catch (Throwable $throwable) {
                    $failure = Coroutine::preferCancellation($failure, $throwable);
                }
            }

            if ($failure !== $exception) {
                // @phpstan-ignore throw.notThrowable (a failure that differs from the original came from cleanup)
                throw $failure;
            }
        }
    }

    /**
     * Build the route cache file.
     *
     * @param array<string, mixed> $compiled
     */
    protected function buildRouteCacheFile(array $compiled): string
    {
        $stub = $this->files->get(__DIR__ . '/internal-stubs/routes.stub');

        return str_replace('{{ routes }}', var_export($compiled, true), $stub);
    }
}
