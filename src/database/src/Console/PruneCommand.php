<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events\ModelPruningFinished;
use Hypervel\Database\Events\ModelPruningStarting;
use Hypervel\Support\Collection;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Finder\Finder;

use function array_unshift;
use function class_exists;
use function in_array;
use function is_a;
use function is_dir;
use function property_exists;
use function realpath;
use function sprintf;
use function str_replace;

#[AsCommand(name: 'model:prune')]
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
     */
    protected function pruneModel(string $model): void
    {
        $instance = new $model;

        $chunkSize = property_exists($instance, 'prunableChunkSize')
            ? $instance->prunableChunkSize
            : (int) $this->option('chunk');

        $total = $model::isPrunable()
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
     * @return Collection<int, class-string>
     *
     * @throws InvalidArgumentException
     */
    protected function models(): Collection
    {
        $models = $this->option('model');
        $except = $this->option('except');

        if ($models && $except) {
            throw new InvalidArgumentException('The --model and --except options cannot be combined.');
        }

        if ($models) {
            return (new Collection($models))
                ->filter(static fn (string $model) => class_exists($model))
                ->values();
        }

        $modules = $this->hypervel->make(ModuleRegistry::class);

        return (new Collection(Finder::create()->in($this->getPath())->files()->name('*.php')))
            ->map(function ($model) use ($modules) {
                $namespace = $this->hypervel->getNamespace();

                return $modules->classFromFile($model->getRealPath()) ?? $namespace . str_replace(
                    ['/', '.php'],
                    ['\\', ''],
                    Str::after($model->getRealPath(), realpath(app_path()) . DIRECTORY_SEPARATOR)
                );
            })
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
                ->map(fn ($path) => base_path($path))
                ->all();
        }

        $paths = [];

        foreach ($this->hypervel->make(ModuleRegistry::class)->enabled() as $module) {
            if (is_dir($path = $module->sourcePath('Models'))) {
                $paths[] = $path;
            }
        }

        // An application that keeps all of its models in modules needs no Models directory of its own.
        if ($paths === [] || is_dir(app_path('Models'))) {
            array_unshift($paths, app_path('Models'));
        }

        return $paths;
    }

    /**
     * Display how many models will be pruned.
     *
     * @param class-string $model
     */
    protected function pretendToPrune(string $model): void
    {
        $instance = new $model;

        $count = $instance->prunable()
            ->when($model::isSoftDeletable(), function ($query) {
                $query->withTrashed();
            })->count();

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
