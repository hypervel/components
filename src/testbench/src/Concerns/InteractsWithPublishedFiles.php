<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Collection;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;
use Throwable;

use function array_filter;
use function array_values;
use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\join_paths;
use function implode;
use function in_array;
use function is_null;
use function sprintf;
use function str_contains;
use function str_ends_with;

/**
 * Provides assertion helpers and cleanup utilities for testing file publishing.
 *
 * @internal
 */
trait InteractsWithPublishedFiles
{
    /**
     * Determine if trait teardown has been registered.
     */
    protected bool $interactsWithPublishedFilesTeardownRegistered = false;

    /**
     * List of existing migration files.
     *
     * @var null|array<int, string>
     */
    protected ?array $cachedExistingMigrationsFiles = null;

    /**
     * Setup Interacts with Published Files environment.
     *
     * @internal
     */
    protected function setUpInteractsWithPublishedFiles(): void
    {
        $this->cacheExistingMigrationsFiles();

        $this->cleanUpPublishedFileSets();
    }

    /**
     * Teardown Interacts with Published Files environment.
     *
     * @internal
     */
    protected function tearDownInteractsWithPublishedFiles(): void
    {
        if ($this->interactsWithPublishedFilesTeardownRegistered === false) {
            $this->interactsWithPublishedFilesTeardownRegistered = true;
            $this->cleanUpPublishedFileSets();
        }
    }

    /**
     * Cache existing migration files.
     *
     * @internal
     */
    protected function cacheExistingMigrationsFiles(): void
    {
        $filesystem = $this->app->make('files');
        $migrationPath = $this->app->databasePath('migrations');

        $this->cachedExistingMigrationsFiles ??= $filesystem->isDirectory($migrationPath)
            ? (new Collection($filesystem->files($migrationPath)))
                ->map($this->publishedFilePath(...))
                ->filter(static fn (string $file) => str_ends_with($file, '.php'))
                ->all()
            : [];
    }

    /**
     * Assert file contains the given strings.
     *
     * @api
     *
     * @param array<int, string> $contains
     */
    protected function assertFileContains(array $contains, string $file, string $message = ''): void
    {
        $this->assertFilenameExists($file);

        $haystack = $this->app->make('files')->get(
            $this->app->basePath($file)
        );

        foreach ($contains as $needle) {
            $this->assertStringContainsString($needle, $haystack, $message);
        }
    }

    /**
     * Assert file does not contain the given strings.
     *
     * @api
     *
     * @param array<int, string> $contains
     */
    protected function assertFileDoesNotContains(array $contains, string $file, string $message = ''): void
    {
        $this->assertFilenameExists($file);

        $haystack = $this->app->make('files')->get(
            $this->app->basePath($file)
        );

        foreach ($contains as $needle) {
            $this->assertStringNotContainsString($needle, $haystack, $message);
        }
    }

    /**
     * Assert file does not contain the given strings.
     *
     * @api
     *
     * @param array<int, string> $contains
     */
    protected function assertFileNotContains(array $contains, string $file, string $message = ''): void
    {
        $this->assertFileDoesNotContains($contains, $file, $message);
    }

    /**
     * Assert migration file contains the given strings.
     *
     * @api
     *
     * @param array<int, string> $contains
     */
    protected function assertMigrationFileContains(array $contains, string $file, string $message = '', ?string $directory = null): void
    {
        $migrationFile = $this->findFirstPublishedMigrationFile($file, $directory);

        $this->assertTrue(! is_null($migrationFile), "Assert migration file {$file} does exist");

        $haystack = $this->app->make('files')->get($migrationFile);

        foreach ($contains as $needle) {
            $this->assertStringContainsString($needle, $haystack, $message);
        }
    }

    /**
     * Assert migration file does not contain the given strings.
     *
     * @api
     *
     * @param array<int, string> $contains
     */
    protected function assertMigrationFileDoesNotContains(array $contains, string $file, string $message = '', ?string $directory = null): void
    {
        $migrationFile = $this->findFirstPublishedMigrationFile($file, $directory);

        $this->assertTrue(! is_null($migrationFile), "Assert migration file {$file} does exist");

        $haystack = $this->app->make('files')->get($migrationFile);

        foreach ($contains as $needle) {
            $this->assertStringNotContainsString($needle, $haystack, $message);
        }
    }

    /**
     * Assert migration file does not contain the given strings.
     *
     * @api
     *
     * @param array<int, string> $contains
     */
    protected function assertMigrationFileNotContains(array $contains, string $file, string $message = '', ?string $directory = null): void
    {
        $this->assertMigrationFileDoesNotContains($contains, $file, $message, $directory);
    }

    /**
     * Assert filename exists.
     *
     * @api
     */
    protected function assertFilenameExists(string $file): void
    {
        $appFile = $this->app->basePath($file);

        $this->assertTrue($this->app->make('files')->exists($appFile), "Assert file {$file} does exist");
    }

    /**
     * Assert filename does not exist.
     *
     * @api
     */
    protected function assertFilenameDoesNotExists(string $file): void
    {
        $appFile = $this->app->basePath($file);

        $this->assertTrue(! $this->app->make('files')->exists($appFile), "Assert file {$file} doesn't exist");
    }

    /**
     * Assert filename does not exist.
     *
     * @api
     */
    protected function assertFilenameNotExists(string $file): void
    {
        $this->assertFilenameDoesNotExists($file);
    }

    /**
     * Assert migration filename exists.
     *
     * @api
     */
    protected function assertMigrationFileExists(string $file, ?string $directory = null): void
    {
        $migrationFile = $this->findFirstPublishedMigrationFile($file, $directory);

        $this->assertTrue(! is_null($migrationFile), "Assert migration file {$file} does exist");
    }

    /**
     * Assert migration filename does not exist.
     *
     * @api
     */
    protected function assertMigrationFileDoesNotExists(string $file, ?string $directory = null): void
    {
        $migrationFile = $this->findFirstPublishedMigrationFile($file, $directory);

        $this->assertTrue(is_null($migrationFile), "Assert migration file {$file} doesn't exist");
    }

    /**
     * Assert migration filename does not exist.
     *
     * @api
     */
    protected function assertMigrationFileNotExists(string $file, ?string $directory = null): void
    {
        $this->assertMigrationFileDoesNotExists($file, $directory);
    }

    /**
     * Removes generated files.
     *
     * @internal
     */
    protected function cleanUpPublishedFiles(): void
    {
        $filesystem = $this->app->make(Filesystem::class);
        $files = (new Collection($this->files ?? []))
            ->map(fn ($file) => str_contains($file, '*')
                ? ($filesystem->glob(join_paths(glob_quote($this->app->basePath()), $file)) ?: [])
                : $this->app->basePath($file))
            ->flatten()
            ->filter(fn ($file) => $filesystem->exists($file))
            ->reject(static fn ($file) => str_ends_with($file, '.gitkeep') || str_ends_with($file, '.gitignore'))
            ->all();

        if ($files !== [] && ! $filesystem->delete($files)) {
            $survivors = array_values(array_filter(
                $files,
                static fn (string $file): bool => $filesystem->exists($file),
            ));

            throw new RuntimeException(sprintf(
                'Unable to remove published files [%s].',
                implode(', ', $survivors),
            ));
        }
    }

    /**
     * Find the first published migration file matching the filename.
     *
     * @api
     */
    protected function findFirstPublishedMigrationFile(string $filename, ?string $directory = null): ?string
    {
        $migrationPath = ! is_null($directory)
            ? $this->app->basePath($directory)
            : $this->app->databasePath('migrations');

        return $this->app->make('files')->glob(join_paths(glob_quote($migrationPath), '*' . glob_quote($filename)))[0] ?? null;
    }

    /**
     * Removes generated migration files.
     *
     * @internal
     */
    protected function cleanUpPublishedMigrationFiles(): void
    {
        $existingFiles = $this->cachedExistingMigrationsFiles;

        // Setup failed before the existing migrations were recorded, so none can be told apart.
        if ($existingFiles === null) {
            return;
        }

        $filesystem = $this->app->make(Filesystem::class);
        $migrationPath = $this->app->databasePath('migrations');

        if (! $filesystem->isDirectory($migrationPath)) {
            return;
        }

        $files = (new Collection($filesystem->files($migrationPath)))
            ->map($this->publishedFilePath(...))
            ->reject(fn (string $file) => in_array($file, $existingFiles, true))
            ->filter(static fn (string $file) => str_ends_with($file, '.php'))
            ->all();

        if ($files !== [] && ! $filesystem->delete($files)) {
            $survivors = array_values(array_filter(
                $files,
                static fn (string $file): bool => $filesystem->exists($file),
            ));

            throw new RuntimeException(sprintf(
                'Unable to remove published migration files [%s].',
                implode(', ', $survivors),
            ));
        }
    }

    /**
     * Remove ordinary and migration publications independently.
     */
    protected function cleanUpPublishedFileSets(): void
    {
        $failure = null;

        try {
            $this->cleanUpPublishedFiles();
        } catch (Throwable $throwable) {
            $failure = $throwable;
        }

        try {
            $this->cleanUpPublishedMigrationFiles();
        } catch (Throwable $throwable) {
            $failure = Coroutine::preferCancellation($failure, $throwable);
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Normalize a published file entry into a filesystem path.
     */
    protected function publishedFilePath(string|SplFileInfo $file): string
    {
        return $file instanceof SplFileInfo ? $file->getPathname() : $file;
    }
}
