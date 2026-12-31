<?php

declare(strict_types=1);

namespace Hypervel\View;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\View\Engine;
use Hypervel\Contracts\View\Factory as FactoryContract;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\Traits\Macroable;
use Hypervel\View\Engines\EngineResolver;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function array_keys;
use function array_merge;
use function bin2hex;
use function count;
use function hash;
use function is_array;
use function random_bytes;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

class Factory implements FactoryContract
{
    use Macroable;
    use Concerns\ManagesComponents;
    use Concerns\ManagesEvents;
    use Concerns\ManagesFragments;
    use Concerns\ManagesLayouts;
    use Concerns\ManagesLoops;
    use Concerns\ManagesStacks;
    use Concerns\ManagesTranslations;

    /**
     * The IoC container instance.
     */
    protected Container $container;

    /**
     * Data that should be available to all templates.
     *
     * @var array<string, mixed>
     */
    protected array $shared = [];

    /**
     * The extension to engine bindings.
     *
     * @var array<string, string>
     */
    protected array $extensions = [
        'blade.php' => 'blade',
        'php' => 'php',
        'css' => 'file',
        'html' => 'file',
    ];

    /**
     * The cached array of engines for paths.
     *
     * @var array<string, string>
     */
    protected array $pathEngineCache = [];

    /**
     * The registered pre-render observers.
     *
     * These are boot-time registrations (e.g. Telescope ViewWatcher, Sentry view
     * tracing) that persist for the worker lifetime. They must NOT be cleared by
     * flushState(), which resets per-render/per-coroutine state (sections, stacks,
     * components, etc.).
     *
     * @var list<callable>
     */
    protected array $renderingObservers = [];

    /**
     * The registered post-render observers.
     *
     * These boot-time registrations persist for the worker lifetime and are
     * intentionally independent from the per-coroutine rendering state.
     *
     * @var list<callable>
     */
    protected array $renderedObservers = [];

    /**
     * Create a new view factory instance.
     */
    public function __construct(
        protected EngineResolver $engines,
        protected ViewFinderInterface $finder,
        protected Dispatcher $events
    ) {
        $this->share('__env', $this);
    }

    /**
     * Clone the factory for isolated render-time namespace changes.
     */
    public function __clone(): void
    {
        // Cloned factories may change namespace hints for one render; the
        // singleton finder and Blade's $__env shared binding must stay isolated.
        $this->finder = clone $this->finder;
        $this->shared['__env'] = $this;
    }

    /**
     * Get the evaluated view contents for the given view.
     */
    public function file(string $path, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        $data = array_merge($mergeData, $this->parseData($data));

        return tap($this->viewInstance($path, $path, $data), function ($view) {
            $this->callCreator($view);
        });
    }

    /**
     * @param array<string, mixed> $data
     * @internal
     */
    public function inlineView(string $template, array $data): ViewContract
    {
        [$name, $path] = $this->container->make('blade.compiler')->inlineViewSource($template);
        $view = $this->viewInstance($name, $path, $data);
        $this->callCreator($view);

        return $view;
    }

    /**
     * Each render owns its files so overlapping renders of the same template cannot delete each other's source.
     *
     * @template TResult
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @param Closure(ViewContract): TResult $render
     * @return TResult
     *
     * @internal
     */
    public function withTemporaryView(string $template, Arrayable|array $data, Closure $render): mixed
    {
        $hash = hash('xxh128', $template);
        $directory = $this->container->make('config')->string('view.compiled');
        $path = $directory . '/' . $hash . '-' . bin2hex(random_bytes(8)) . '.blade.php';
        $files = $this->container->make('files');
        $compiler = $this->container->make('blade.compiler');
        $files->ensureDirectoryExists($directory);

        try {
            if ($files->put($path, $template) !== strlen($template)) {
                throw new RuntimeException("Unable to write the complete temporary Blade view [{$path}].");
            }

            $view = $this->viewInstance('__components::' . $hash, $path, $this->parseData($data));
            $this->callCreator($view);

            return $render($view);
        } finally {
            unset($this->pathEngineCache[$path]);
            @unlink($path);

            @unlink($compiler->getCompiledPath($path));
            $compiler->forgetCompiledPath($path);
        }
    }

    /**
     * Get the evaluated view contents for the given view.
     */
    public function make(string $view, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        $path = $this->finder->find(
            $view = $this->normalizeName($view)
        );

        // Next, we will create the view instance and call the view creator for the view
        // which can set any data, etc. Then we will return the view instance back to
        // the caller for rendering or performing other view manipulations on this.
        $data = array_merge($mergeData, $this->parseData($data));

        return tap($this->viewInstance($view, $path, $data), function ($view) {
            $this->callCreator($view);
        });
    }

    /**
     * Get the first view that actually exists from the given list.
     *
     * @throws InvalidArgumentException
     */
    public function first(array $views, Arrayable|array $data = [], array $mergeData = []): ViewContract
    {
        foreach ($views as $view) {
            if ($this->exists($view)) {
                return $this->make($view, $data, $mergeData);
            }
        }

        throw new InvalidArgumentException('None of the views in the given array exist.');
    }

    /**
     * Get the rendered content of the view based on a given condition.
     */
    public function renderWhen(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string
    {
        if (! $condition) {
            return '';
        }

        return $this->make($view, $this->parseData($data), $mergeData)->render();
    }

    /**
     * Get the rendered content of the view based on the negation of a given condition.
     */
    public function renderUnless(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string
    {
        return $this->renderWhen(! $condition, $view, $data, $mergeData);
    }

    /**
     * Get the rendered contents of a partial from a loop.
     */
    public function renderEach(string $view, array $data, string $iterator, string $empty = 'raw|'): string
    {
        $result = '';

        // If is actually data in the array, we will loop through the data and append
        // an instance of the partial view to the final result HTML passing in the
        // iterated value of this data array, allowing the views to access them.
        if (count($data) > 0) {
            foreach ($data as $key => $value) {
                $result .= $this->make(
                    $view,
                    ['key' => $key, $iterator => $value]
                )->render();
            }
        }

        // If there is no data in the array, we will render the contents of the empty
        // view. Alternatively, the "empty view" could be a raw string that begins
        // with "raw|" for convenience and to let this know that it is a string.
        else {
            $result = str_starts_with($empty, 'raw|')
                ? substr($empty, 4)
                // @phpstan-ignore argument.type (the empty result can be a raw string or a view name selected at runtime)
                : $this->make($empty)->render();
        }

        return $result;
    }

    /**
     * Normalize a view name.
     *
     * Caching caller-supplied names on this worker-wide factory would allow unbounded growth.
     */
    protected function normalizeName(string $name): string
    {
        return ViewName::normalize($name);
    }

    /**
     * Parse the given data into a raw array.
     *
     * @return array<array-key, mixed>
     */
    protected function parseData(mixed $data): array
    {
        return $data instanceof Arrayable ? $data->toArray() : $data;
    }

    /**
     * Create a new view instance from the given arguments.
     *
     * @param array<array-key, mixed>|Arrayable<array<array-key, mixed>> $data
     */
    protected function viewInstance(string $view, string $path, Arrayable|array $data): ViewContract
    {
        return new View($this, $this->getEngineFromPath($path), $view, $path, $data);
    }

    /**
     * Determine if a given view exists.
     */
    public function exists(string $view): bool
    {
        try {
            $this->finder->find($view);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Get the appropriate view engine for the given path.
     *
     * @throws InvalidArgumentException
     */
    public function getEngineFromPath(string $path): Engine
    {
        if (isset($this->pathEngineCache[$path])) {
            return $this->engines->resolve($this->pathEngineCache[$path]);
        }

        if (! $extension = $this->getExtension($path)) {
            throw new InvalidArgumentException("Unrecognized extension in file: {$path}.");
        }

        return $this->engines->resolve(
            $this->pathEngineCache[$path] = $this->extensions[$extension]
        );
    }

    /**
     * Get the extension used by the view file.
     */
    protected function getExtension(string $path): ?string
    {
        $extensions = array_keys($this->extensions);

        return Arr::first($extensions, function ($value) use ($path) {
            return str_ends_with($path, '.' . $value);
        });
    }

    /**
     * Add a piece of shared data to the environment.
     *
     * Shared data persists on the singleton factory for the worker lifetime
     * and is visible to every request handled by that worker.
     */
    #[BootOnly(whenShared: true)]
    public function share(array|string $key, mixed $value = null): mixed
    {
        $keys = is_array($key) ? $key : [$key => $value];

        foreach ($keys as $key => $value) {
            $this->shared[$key] = $value;
        }

        return $value;
    }

    /**
     * Increment the rendering counter.
     */
    public function incrementRender(): void
    {
        ++RenderState::current()->renderCount;
    }

    /**
     * Decrement the rendering counter.
     */
    public function decrementRender(): void
    {
        $state = RenderState::existing();

        if ($state !== null && $state->renderCount > 0) {
            --$state->renderCount;
        }
    }

    /**
     * Register a pre-render observer.
     *
     * The observer is called before each view's engine executes, receiving
     * the View instance. Observers persist for the worker lifetime on this
     * singleton.
     */
    #[BootOnly(whenShared: true)]
    public function observeRendering(callable $observer): void
    {
        $this->renderingObservers[] = $observer;
    }

    /**
     * Notify pre-render observers that a view is about to render.
     */
    public function notifyRendering(ViewContract $view): void
    {
        foreach ($this->renderingObservers as $observer) {
            $observer($view);
        }
    }

    /**
     * Register a post-render observer.
     *
     * The observer is called after each view's engine completes, receiving
     * the View instance and any rendering failure or cancellation. Observers
     * persist for the worker lifetime on this singleton.
     */
    #[BootOnly(whenShared: true)]
    public function observeRendered(callable $observer): void
    {
        $this->renderedObservers[] = $observer;
    }

    /**
     * Determine if any post-render observers are registered.
     */
    public function hasRenderedObservers(): bool
    {
        return $this->renderedObservers !== [];
    }

    /**
     * Notify post-render observers that a view finished rendering.
     *
     * Every observer is notified, so each one that started can finish; a later
     * observer's cancellation takes precedence over an earlier failure, and a
     * displaced observer failure is reported.
     */
    public function notifyRendered(ViewContract $view, ?Throwable $exception): void
    {
        $observerException = null;

        foreach ($this->renderedObservers as $observer) {
            try {
                $observer($view, $exception);
            } catch (Throwable $throwable) {
                // An observer that rethrows the rendering failure adds none; the renderer throws it.
                if ($throwable !== $exception) {
                    $observerException = FailureReporter::preferCancellation($observerException, $throwable);
                }
            }
        }

        if ($observerException !== null) {
            throw $observerException;
        }
    }

    /**
     * Get the rendering counter.
     */
    protected function getRenderCount(): int
    {
        return RenderState::existing()->renderCount ?? 0;
    }

    /**
     * Check if there are no active render operations.
     */
    public function doneRendering(): bool
    {
        return (RenderState::existing()->renderCount ?? 0) === 0;
    }

    /**
     * Determine if the given once token has been rendered.
     */
    public function hasRenderedOnce(string $id): bool
    {
        return isset(RenderState::existing()->renderedOnce[$id]);
    }

    /**
     * Mark the given once token as having been rendered.
     */
    public function markAsRenderedOnce(string $id): void
    {
        RenderState::current()->renderedOnce[$id] = true;
    }

    /**
     * Add a location to the array of view locations.
     *
     * The location persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function addLocation(string $location): void
    {
        $this->finder->addLocation($location);
    }

    /**
     * Prepend a location to the array of view locations.
     *
     * The location persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     */
    #[BootOnly(whenShared: true)]
    public function prependLocation(string $location): void
    {
        $this->finder->prependLocation($location);
    }

    /**
     * Add a new namespace to the loader.
     *
     * The namespace persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function addNamespace(string $namespace, string|array $hints): static
    {
        $this->finder->addNamespace($namespace, $hints);

        return $this;
    }

    /**
     * Prepend a new namespace to the loader.
     *
     * The namespace persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function prependNamespace(string $namespace, string|array $hints): static
    {
        $this->finder->prependNamespace($namespace, $hints);

        return $this;
    }

    /**
     * Replace the namespace hints for the given namespace.
     *
     * The namespace persists on the shared factory's finder for the worker
     * lifetime and affects every subsequent request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function replaceNamespace(string $namespace, string|array $hints): static
    {
        $this->finder->replaceNamespace($namespace, $hints);

        return $this;
    }

    /**
     * Register a valid view extension and its engine.
     *
     * On the shared factory, the extension persists for the worker lifetime and
     * affects every subsequent request. A given resolver is also registered on
     * the engine resolver, which cloned factories share and which is usually the
     * application's worker-shared resolver.
     */
    #[BootOnly(whenShared: true)]
    public function addExtension(string $extension, string $engine, ?Closure $resolver = null): void
    {
        $this->finder->addExtension($extension);

        if (isset($resolver)) {
            $this->engines->register($engine, $resolver);
        }

        unset($this->extensions[$extension]);

        $this->extensions = array_merge([$extension => $engine], $this->extensions);

        $this->pathEngineCache = [];
    }

    /**
     * Flush all of the factory state like sections and stacks.
     */
    public function flushState(): void
    {
        // Subclasses may extend the individual flush methods.
        if (static::class === self::class) {
            CoroutineContext::forget(RenderState::CONTEXT_KEY);

            return;
        }

        if ($state = RenderState::existing()) {
            $state->renderCount = 0;
            $state->renderedOnce = [];
            $state->translationReplacements = [];
        }

        $this->flushSections();
        $this->flushStacks();
        $this->flushComponents();
        $this->flushLoops();
        $this->flushFragments();
    }

    /**
     * Flush all of the section contents if done rendering.
     */
    public function flushStateIfDoneRendering(): void
    {
        if ($this->doneRendering()) {
            $this->flushState();
        }
    }

    /**
     * Get the extension to engine bindings.
     *
     * @return array<string, string>
     */
    public function getExtensions(): array
    {
        return $this->extensions;
    }

    /**
     * Get the engine resolver instance.
     */
    public function getEngineResolver(): EngineResolver
    {
        return $this->engines;
    }

    /**
     * Get the view finder instance.
     */
    public function getFinder(): ViewFinderInterface
    {
        return $this->finder;
    }

    /**
     * Set the view finder instance.
     *
     * Swaps the finder on the singleton View Factory used by every coroutine;
     * per-request use races and changes resolution for all concurrent renders.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setFinder(ViewFinderInterface $finder): void
    {
        $this->finder = $finder;
    }

    /**
     * Get the event dispatcher instance.
     */
    public function getDispatcher(): Dispatcher
    {
        return $this->events;
    }

    /**
     * Set the event dispatcher instance.
     *
     * Swaps the dispatcher on the singleton View Factory used by every coroutine;
     * per-request use races and breaks every concurrent view event.
     */
    #[TestsOnly(whenShared: true)]
    public function setDispatcher(Dispatcher $events): void
    {
        $this->events = $events;
    }

    /**
     * Get the IoC container instance.
     */
    public function getContainer(): Container
    {
        return $this->container;
    }

    /**
     * Set the IoC container instance.
     *
     * Swaps the container on the singleton View Factory used by every coroutine;
     * per-request use races and breaks every concurrent view resolution.
     */
    #[TestsOnly(whenShared: true)]
    public function setContainer(Container $container): void
    {
        $this->container = $container;
    }

    /**
     * Get an item from the shared data.
     */
    public function shared(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->getShared(), $key, $default);
    }

    /**
     * Get all of the shared data for the environment.
     */
    public function getShared(): array
    {
        return $this->mergeSharedData([]);
    }

    /**
     * Merge shared data into the given view data.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function mergeSharedData(array $data): array
    {
        return array_merge($this->shared, RequestSharedData::all(), $data);
    }
}
