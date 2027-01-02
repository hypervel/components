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
        $filesystem = $this->app->make(Filesystem::class);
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
        $this->assertPublishedContents($contains, $file, $message, negate: false);
    }

    /**
     * @api
     * @param array<int, string> $contains
     */
    protected function assertFileNotContains(array $contains, string $file, string $message = ''): void
    {
        $this->assertPublishedContents($contains, $file, $message, negate: true);
    }

    /**
     * @api
     * @param array<int, string> $contains
     */
    protected function assertMigrationFileContains(array $contains, string $file, string $message = '', ?string $directory = null): void
    {
        $this->assertPublishedContents($contains, $file, $message, negate: false, migration: true, directory: $directory);
    }

    /**
     * @api
     * @param array<int, string> $contains
     */
    protected function assertMigrationFileNotContains(array $contains, string $file, string $message = '', ?string $directory = null): void
    {
        $this->assertPublishedContents($contains, $file, $message, negate: true, migration: true, directory: $directory);
    }

    /** @param array<int, string> $contains */
    private function assertPublishedContents(array $contains, string $file, string $message, bool $negate, bool $migration = false, ?string $directory = null): void
    {
        if ($contains === [] || (! $negate && in_array('', $contains, true))) {
            $this->fail('Provide at least one nonempty substring.');
        }

        if ($migration) {
            $path = $this->findFirstPublishedMigrationFile($file, $directory);
            $this->assertNotNull($path, "Missing published migration [{$file}].");
        } else {
            $this->assertFilenameExists($file);
            $path = $this->app->basePath($file);
        }

        $contents = $this->app->make(Filesystem::class)->get($path);

        foreach ($contains as $needle) {
            if ($negate) {
                $this->assertStringNotContainsString($needle, $contents, $message);
            } else {
                $this->assertStringContainsString($needle, $contents, $message);
            }
        }
    }

    /**
     * Assert filename exists.
     *
     * @api
     */
    protected function assertFilenameExists(string $file): void
    {
        $this->assertTrue($this->app->make(Filesystem::class)->exists($this->app->basePath($file)), "Missing published file [{$file}].");
    }

    /** @api */
    protected function assertFilenameNotExists(string $file): void
    {
        $this->assertFalse($this->app->make(Filesystem::class)->exists($this->app->basePath($file)), "Unexpected published file [{$file}].");
    }

    /**
     * Assert migration filename exists.
     *
     * @api
     */
    protected function assertMigrationFileExists(string $file, ?string $directory = null): void
    {
        $this->assertNotNull($this->findFirstPublishedMigrationFile($file, $directory), "Missing published migration [{$file}].");
    }

    /** @api */
    protected function assertMigrationFileNotExists(string $file, ?string $directory = null): void
    {
        $this->assertNull($this->findFirstPublishedMigrationFile($file, $directory), "Unexpected published migration [{$file}].");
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
                ? $filesystem->glob(join_paths(glob_quote($this->app->basePath()), $file))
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
        $migrationPath = $directory !== null
            ? $this->app->basePath($directory)
            : $this->app->databasePath('migrations');

        $pattern = join_paths(glob_quote($migrationPath), '*' . glob_quote($filename));

        return $this->app->make(Filesystem::class)->glob($pattern)[0] ?? null;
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
