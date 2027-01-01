<?php

declare(strict_types=1);

namespace Hypervel\Database\Migrations;

use Closure;
use Exception;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Date;

use function dirname;
use function Hypervel\Filesystem\glob_quote;
use function str_replace;

class MigrationCreator
{
    /**
     * The registered post create hooks.
     *
     * @var (Closure(?string, string): void)[]
     */
    protected array $postCreate = [];

    /**
     * Create a new migration creator instance.
     */
    public function __construct(
        protected Filesystem $files,
        protected ?string $customStubPath = null
    ) {
    }

    /**
     * Create a new migration at the given path.
     *
     * @throws Exception
     */
    public function create(string $name, string $path, ?string $table = null, bool $create = false, ?string $stubPath = null): string
    {
        return $this->prepare($name, $path, $table, $create, $stubPath)();
    }

    /**
     * @internal
     * @return Closure(): string
     */
    public function prepare(string $name, string $path, ?string $table = null, bool $create = false, ?string $stubPath = null): Closure
    {
        $stub = $stubPath === null
            ? $this->getStub($table, $create)
            : $this->files->get($stubPath);

        $path = $this->getPath($name, $path);

        $contents = $this->populateStub($stub, $table);

        return function () use ($path, $contents, $table): string {
            $this->files->ensureDirectoryExists(dirname($path));
            $this->files->replace($path, $contents);
            $this->firePostCreateHooks($table, $path);

            return $path;
        };
    }

    protected function getStub(?string $table, bool $create): string
    {
        $file = match (true) {
            $table === null => '/migration.stub',
            $create => '/migration.create.stub',
            default => '/migration.update.stub',
        };

        if ($this->customStubPath !== null && $this->files->exists($this->customStubPath . $file)) {
            return $this->files->get($this->customStubPath . $file);
        }

        return $this->files->get($this->stubPath() . $file);
    }

    protected function populateStub(string $stub, ?string $table): string
    {
        return $table === null ? $stub : str_replace(['DummyTable', '{{ table }}', '{{table}}'], $table, $stub);
    }

    protected function getPath(string $name, string $path): string
    {
        return $path . '/' . $this->getDatePrefix($path) . '_' . $name . '.php';
    }

    /**
     * Fire the registered post create hooks.
     */
    protected function firePostCreateHooks(?string $table, string $path): void
    {
        foreach ($this->postCreate as $callback) {
            $callback($table, $path);
        }
    }

    /**
     * Register a post migration create hook.
     *
     * Hooks persist on the shared migration creator for the worker lifetime and
     * run for every subsequent migration creation.
     *
     * @param Closure(?string, string): void $callback
     */
    #[BootOnly(whenShared: true)]
    public function afterCreate(Closure $callback): void
    {
        $this->postCreate[] = $callback;
    }

    /**
     * Get the date prefix for the migration.
     */
    protected function getDatePrefix(string $path): string
    {
        $date = Date::now();

        while ($this->files->glob(glob_quote($path) . '/' . $date->format('Y_m_d_His') . '_*.php') !== []) {
            $date = $date->addSecond();
        }

        return $date->format('Y_m_d_His');
    }

    /**
     * Get the path to the stubs.
     */
    public function stubPath(): string
    {
        return __DIR__ . '/stubs';
    }

    /**
     * Get the filesystem instance.
     */
    public function getFilesystem(): Filesystem
    {
        return $this->files;
    }
}
