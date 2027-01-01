<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelDiscovery;
use Hypervel\Database\Events\ModelPruningFinished;
use Hypervel\Database\Events\ModelPruningStarting;
use Hypervel\Support\Collection;
use ReflectionClass;

use function array_filter;
use function array_map;
use function array_values;
use function class_exists;
use function is_a;
use function property_exists;
use function sprintf;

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
     */
    protected function models(): Collection
    {
        // Read the whole selection before discovery. A blank entry would prune every model or scan the project root.
        $models = $this->optionStrings('model');
        $except = $this->optionStrings('except');
        $paths = $this->optionStrings('path');

        if ($models !== [] && $except !== []) {
            $this->fail('The --model and --except options cannot be combined.');
        }

        if ($models !== []) {
            return new Collection(array_values(array_filter($models, static fn (string $model): bool => is_a($model, Model::class, true))));
        }

        $excluded = [];

        foreach ($except as $model) {
            if (! is_a($model, Model::class, true)) {
                $this->fail("The --except option requires model classes, [{$model}] given.");
            }

            // The declared name, so a leading backslash or different case still excludes the model.
            $excluded[(new ReflectionClass($model))->getName()] = true;
        }

        return $this->hypervel->make(ModelDiscovery::class)
            ->classesIn($this->getPath($paths))
            ->filter(fn (string $model): bool => ! isset($excluded[$model]) && $this->isPrunable($model))
            ->values();
    }

    /**
     * Get the path where models are located.
     *
     * Without the path option, these are the application's Models directory and
     * the Models directory of every enabled module.
     *
     * @param list<string> $paths the paths given to the path option
     * @return string|string[]
     */
    protected function getPath(array $paths): array|string
    {
        if ($paths !== []) {
            return array_map($this->hypervel->basePath(...), $paths);
        }

        $paths = $this->hypervel->make(ModelDiscovery::class)->directories();

        // Preserve Symfony Finder's missing-directory failure when neither app/Models nor a module Models directory exists.
        return $paths === [] ? [$this->hypervel->path('Models')] : $paths;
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
