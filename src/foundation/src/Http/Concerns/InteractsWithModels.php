<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Http\Concerns;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\Str;

use function array_filter;
use function array_values;
use function class_exists;
use function is_array;
use function is_null;

trait InteractsWithModels
{
    /**
     * Retrieve the model identified by the given input.
     *
     * @template TModel of Model
     *
     * @param null|class-string<TModel>|Closure $modelClass
     * @param null|(Closure(Builder<TModel>): mixed) $callback
     * @return null|TModel
     */
    public function model(string $key, Closure|string|null $modelClass = null, ?Closure $callback = null): ?Model
    {
        if (is_null($id = $this->modelIdentifier($key))) {
            return null;
        }

        return $this->newModelQuery($key, $modelClass, $callback)
            ->whereKey($id)
            ->first();
    }

    /**
     * Retrieve the model identified by the given input or throw an exception.
     *
     * @template TModel of Model
     *
     * @param null|class-string<TModel>|Closure $modelClass
     * @param null|(Closure(Builder<TModel>): mixed) $callback
     * @return TModel
     *
     * @throws ModelNotFoundException<TModel>
     */
    public function modelOrFail(string $key, Closure|string|null $modelClass = null, ?Closure $callback = null): Model
    {
        return $this->newModelQuery($key, $modelClass, $callback)
            ->whereKey($this->modelIdentifier($key))
            ->firstOrFail();
    }

    /**
     * Retrieve the models identified by the given input.
     *
     * @template TModel of Model
     *
     * @param null|class-string<TModel>|Closure $modelClass
     * @param null|(Closure(Builder<TModel>): mixed) $callback
     * @return Collection<int, TModel>
     */
    public function models(string $key, Closure|string|null $modelClass = null, ?Closure $callback = null): Collection
    {
        return $this->newModelQuery($key, $modelClass, $callback)
            ->findMany($this->modelIdentifiers($key));
    }

    /**
     * Get the single model identifier from the given input.
     */
    protected function modelIdentifier(string $key): mixed
    {
        $id = $this->input($key);

        return $this->isNotFilled($key) || is_array($id) ? null : $id;
    }

    /**
     * Get the model identifiers from the given input.
     *
     * @return list<mixed>
     */
    protected function modelIdentifiers(string $key): array
    {
        return array_values(array_filter(
            $this->array($key),
            fn (mixed $id): bool => ! is_array($id)
        ));
    }

    /**
     * Create a model query for the given input key.
     *
     * @template TModel of Model
     *
     * @param null|class-string<TModel>|Closure $modelClass
     * @param null|(Closure(Builder<TModel>): mixed) $callback
     * @return Builder<TModel>
     */
    protected function newModelQuery(string $key, Closure|string|null $modelClass = null, ?Closure $callback = null): Builder
    {
        if ($modelClass instanceof Closure) {
            $callback = $modelClass;
            $modelClass = null;
        }

        $modelClass ??= $this->guessModelClass($key);

        $query = $modelClass::query();

        if ($callback) {
            $query->where($callback);
        }

        // @phpstan-ignore return.type (Without a model class, TModel resolves to its Model bound, which the guessed model class satisfies.)
        return $query;
    }

    /**
     * Guess the model class for the given input key.
     *
     * A form request that belongs to a module looks in its module's Models and
     * root namespaces before the application's.
     *
     * @return class-string<Model>
     */
    protected function guessModelClass(string $key): string
    {
        $name = Str::studly(Str::singular(Str::chopEnd($key, ['_ids', '_id'])));

        $module = $this->container->make(ModuleRegistry::class)->forClass(static::class);

        if ($module !== null) {
            if (class_exists($module->namespace() . 'Models\\' . $name)) {
                // @phpstan-ignore return.type (the input key names one of the application's models)
                return $module->namespace() . 'Models\\' . $name;
            }

            if (class_exists($module->namespace() . $name)) {
                // @phpstan-ignore return.type (the input key names one of the application's models)
                return $module->namespace() . $name;
            }
        }

        $namespace = $this->container->make(Application::class)->getNamespace();

        // @phpstan-ignore return.type (the input key names one of the application's models)
        return class_exists($namespace . 'Models\\' . $name)
            ? $namespace . 'Models\\' . $name
            : $namespace . $name;
    }
}
