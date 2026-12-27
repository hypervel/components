<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events\ModelPruningFinished;
use Hypervel\Database\Events\ModelPruningStarting;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
use InvalidArgumentException;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

use function array_unique;
use function array_values;
use function class_exists;
use function in_array;
use function is_a;
use function is_dir;
use function is_string;
use function property_exists;
use function realpath;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

class PruneCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'model:prune
                                {--model=* : Class names of the models to be pruned}
                                {--except=* : Class names of the models to be excluded from pruning}
                                {--path=* : Path(s) to directories where models are located, relative to the base path}
                                {--chunk=1000 : The number of models to retrieve per chunk of models to be deleted}
                                {--pretend : Display the number of prunable records found instead of deleting them}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune models that are no longer needed';

    /**
     * Execute the console command.
     */
    public function handle(Dispatcher $events): void
    {
        $models = $this->models();

        if ($models->isEmpty()) {
            $this->components->info('No prunable models found.');

            return;
        }

        if ($this->option('pretend')) {
            $models->each(function ($model) {
                $this->pretendToPrune($model);
            });

            return;
        }

        if ($events->hasListeners(ModelPruningStarting::class)) {
            $events->dispatch(new ModelPruningStarting($models->all()));
        }

        $models->each(function ($model) {
            $this->pruneModel($model);
        });

        if ($events->hasListeners(ModelPruningFinished::class)) {
            $events->dispatch(new ModelPruningFinished($models->all()));
        }
    }

    /**
     * Prune the given model.
     *
     * @param class-string<Model> $model
     */
    protected function pruneModel(string $model): void
    {
        $instance = new $model;

        $chunkSize = property_exists($instance, 'prunableChunkSize')
            ? $instance->prunableChunkSize
            : (int) $this->option('chunk');

        $total = $model::isPrunable()
            // @phpstan-ignore method.notFound (Both pruning traits provide pruneAll.)
            ? $instance->pruneAll($chunkSize)
            : 0;

        if ($total === 0) {
            $this->components->info("No prunable [{$model}] records found.");

            return;
        }

        $this->newLine();

        $this->components->info(sprintf('Pruning [%s] records.', $model));
        $this->components->twoColumnDetail($model, "{$total} records");
    }

    /**
     * Determine the models that should be pruned.
     *
     * @return Collection<int, class-string<Model>>
     *
     * @throws InvalidArgumentException
     */
    protected function models(): Collection
    {
        $models = $this->option('model');
        $except = Arr::wrap($this->option('except'));

        if ($models && $except) {
            throw new InvalidArgumentException('The --model and --except options cannot be combined.');
        }

        if (in_array(null, $except, true)) {
            throw new InvalidArgumentException('The --except option requires a value.');
        }

        if ($models) {
            $prunable = [];

            foreach (Arr::wrap($models) as $model) {
                if ($model === null) {
                    throw new InvalidArgumentException('The --model option requires a value.');
                }

                if (is_a($model, Model::class, true)) {
                    $prunable[] = $model;
                }
            }

            return new Collection($prunable);
        }

        $modules = $this->hypervel->make(ModuleRegistry::class);

        return (new Collection(Finder::create()->in($this->getPath())->files()->name('*.php')))
            ->map(function ($file) use ($modules): ?string {
                $realPath = $file->getRealPath();

                return is_string($realPath) ? $this->classFromFile($realPath, $modules) : null;
            })
            ->filter(static fn (?string $class): bool => $class !== null)
            ->when(! empty($except), fn ($models) => $models->reject(fn ($model) => in_array($model, $except)))
            ->filter(fn ($model) => $this->isPrunable($model))
            ->values();
    }

    /**
     * Get the path where models are located.
     *
     * Without the path option, these are the application's Models directory and
     * the Models directory of every enabled module.
     *
     * @return string|string[]
     */
    protected function getPath(): array|string
    {
        if (! empty($path = $this->option('path'))) {
            return (new Collection($path))
                ->map(fn ($path) => base_path($path ?? throw new InvalidArgumentException('The --path option requires a value.')))
                ->all();
        }

        $paths = [];

        if (is_dir($appModels = $this->hypervel->path('Models')) && ($realPath = realpath($appModels)) !== false) {
            $paths[] = $realPath;
        }

        foreach ($this->hypervel->make(ModuleRegistry::class)->enabled() as $module) {
            if (is_dir($moduleModels = $module->sourcePath('Models')) && ($realPath = realpath($moduleModels)) !== false) {
                $paths[] = $realPath;
            }
        }

        // Preserve Symfony Finder's missing-directory failure when neither app/Models nor a module Models directory exists.
        return $paths === [] ? [$this->hypervel->path('Models')] : array_values(array_unique($paths));
    }

    /**
     * Resolve the conventional class name for a file's real path.
     */
    protected function classFromFile(string $realPath, ModuleRegistry $modules): ?string
    {
        if (($moduleClass = $modules->classFromFile($realPath)) !== null) {
            return $moduleClass;
        }

        if (! str_ends_with($realPath, '.php')) {
            return null;
        }

        $appPath = realpath($this->hypervel->path());

        if ($appPath === false) {
            return null;
        }

        $prefix = $appPath . DIRECTORY_SEPARATOR;

        if (! str_starts_with($realPath, $prefix)) {
            return null;
        }

        return $this->hypervel->getNamespace() . str_replace(
            '/',
            '\\',
            substr($realPath, strlen($prefix), -4),
        );
    }

    /**
     * Display how many models will be pruned.
     *
     * @param class-string<Model> $model
     */
    protected function pretendToPrune(string $model): void
    {
        $count = $model::isPrunable()
            // @phpstan-ignore method.notFound (Both pruning traits provide prunable.)
            ? (new $model)->prunable()
                ->when($model::isSoftDeletable(), function ($query) {
                    $query->withTrashed();
                })->count()
            : 0;

        if ($count === 0) {
            $this->components->info("No prunable [{$model}] records found.");
        } else {
            $this->components->info("{$count} [{$model}] records will be pruned.");
        }
    }

    /**
     * Determine if the given model is prunable.
     *
     * @phpstan-assert-if-true class-string<Model> $model
     */
    protected function isPrunable(string $model): bool
    {
        return class_exists($model)
            && is_a($model, Model::class, true)
            && ! (new ReflectionClass($model))->isAbstract()
            && $model::isPrunable();
    }
}
