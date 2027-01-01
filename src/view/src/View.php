<?php

declare(strict_types=1);

namespace Hypervel\View;

use ArrayAccess;
use BadMethodCallException;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\MessageBag as MessageBagContract;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\Support\Renderable;
use Hypervel\Contracts\View\Engine;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\HtmlString;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\ViewErrorBag;
use InvalidArgumentException;
use Stringable;
use Throwable;

use function array_key_exists;
use function array_merge;
use function array_slice;
use function count;
use function implode;
use function is_array;
use function sprintf;
use function str_starts_with;
use function substr;

/**
 * @implements ArrayAccess<string, mixed>
 */
class View implements ArrayAccess, Htmlable, Stringable, ViewContract
{
    use Macroable {
        __call as macroCall;
    }

    /**
     * The array of view data.
     *
     * @var array<string, mixed>
     */
    protected array $data;

    /**
     * Create a new view instance.
     */
    public function __construct(
        protected Factory $factory,
        protected Engine $engine,
        protected string $view,
        protected string $path,
        mixed $data = []
    ) {
        $this->data = $data instanceof Arrayable ? $data->toArray() : (array) $data;
    }

    /**
     * Get the evaluated contents of a given fragment.
     */
    public function fragment(string $fragment): HtmlString
    {
        return new HtmlString($this->fragments([$fragment]));
    }

    /**
     * Get the evaluated contents for a given array of fragments or return all fragments.
     */
    public function fragments(?array $fragments = null): string
    {
        if ($fragments === []) {
            return '';
        }

        $state = RenderState::existing();
        if ($state !== null && $state->renderCount > 0) {
            $parentFragments = $state->fragments;
            $state->fragments = [];
        }

        try {
            return $this->doRender(function () use ($fragments): string {
                $rendered = $this->factory->getFragments();
                if ($fragments === null) {
                    return implode('', $rendered);
                }

                $content = '';
                foreach ($fragments as $name) {
                    $content .= $rendered[$name] ?? throw new InvalidArgumentException("Fragment [{$name}] not found in view [{$this->view}].");
                }

                return $content;
            });
        } finally {
            if (isset($parentFragments)) {
                RenderState::current()->fragments = $parentFragments;
            }
        }
    }

    /**
     * Get the evaluated contents of a given fragment if the given condition is true.
     */
    public function fragmentIf(bool $boolean, string $fragment): string|Htmlable
    {
        if ($boolean) {
            return $this->fragment($fragment);
        }

        return $this->render();
    }

    /**
     * Get the evaluated contents for a given array of fragments if the given condition is true.
     */
    public function fragmentsIf(bool $boolean, ?array $fragments = null): string
    {
        if ($boolean) {
            return $this->fragments($fragments);
        }

        return $this->render();
    }

    /**
     * Get the string contents of the view.
     *
     * @param null|(callable(View, string): ?string) $callback
     * @throws Throwable
     */
    public function render(?callable $callback = null): string
    {
        return $this->doRender($callback);
    }

    /**
     * Render the view and return the callback result or the contents.
     *
     * @template TValue
     *
     * @param null|(callable(View, string): TValue) $callback
     * @return ($callback is null ? string : (TValue is null|void ? string : TValue))
     * @throws Throwable
     */
    protected function doRender(?callable $callback = null): mixed
    {
        $state = RenderState::existing();
        $parent = null;

        if ($state !== null && $state->renderCount > 0) {
            // A parent can catch a failed include. Save its stacks, but keep only the length
            // of the append-only @once map so each new ID doesn't copy all earlier entries.
            $parent = clone $state;
            $parent->renderedOnce = [];
            $onceCount = count($state->renderedOnce);
        }

        try {
            $contents = $this->renderContents();

            $response = isset($callback) ? $callback($this, $contents) : null;

            // Once we have the contents of the view, we will flush the sections if we are
            // done rendering all views so that there is nothing left hanging over when
            // another view gets rendered in the future by the application developer.
            $this->factory->flushStateIfDoneRendering();

            return $response ?? $contents;
        } catch (Throwable $e) {
            if ($parent !== null) {
                $parent->renderedOnce = array_slice(RenderState::existing()->renderedOnce ?? [], 0, $onceCount, true);
                CoroutineContext::set(RenderState::CONTEXT_KEY, $parent);
            } else {
                $this->factory->flushState();
            }

            throw $e;
        }
    }

    /**
     * Get the contents of the view instance.
     */
    protected function renderContents(): string
    {
        // We will keep track of the number of views being rendered so we can flush
        // the section after the complete rendering operation is done. This will
        // clear out the sections for any separate views that may be rendered.
        $this->factory->incrementRender();

        $this->factory->callComposer($this);

        if ($this->factory->hasRenderedObservers()) {
            return $this->renderContentsWithObservers();
        }

        $this->factory->notifyRendering($this);

        $contents = $this->getContents();

        // Once we've finished rendering the view, we'll decrement the render count
        // so that each section gets flushed out next time a view is created and
        // no old sections are staying around in the memory of an environment.
        $this->factory->decrementRender();

        return $contents;
    }

    /**
     * Get the view contents while notifying completion observers.
     */
    protected function renderContentsWithObservers(): string
    {
        $contents = '';
        $exception = null;

        try {
            $this->factory->notifyRendering($this);
            $contents = $this->getContents();
        } catch (Throwable $throwable) {
            // Cancellation is passed on too, so observers that started can finish.
            $exception = $throwable;
        }

        try {
            $this->factory->notifyRendered($this, $exception);
        } catch (Throwable $throwable) {
            $exception = FailureReporter::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }

        $this->factory->decrementRender();

        return $contents;
    }

    /**
     * Get the evaluated contents of the view.
     */
    protected function getContents(): string
    {
        return $this->engine->get($this->path, $this->gatherData());
    }

    /**
     * Get the data bound to the view instance.
     */
    public function gatherData(): array
    {
        $data = $this->factory->mergeSharedData($this->data);

        foreach ($data as $key => $value) {
            if ($value instanceof Renderable) {
                $data[$key] = $value->render();
            }
        }

        return $data;
    }

    /**
     * Get the sections of the rendered view.
     *
     * This function is similar to render. We need to call `renderContents` function first.
     * Because sections are only populated during the view rendering process.
     *
     * @return array<string, string>
     *
     * @throws Throwable
     */
    public function renderSections(): array
    {
        return $this->doRender(fn () => $this->factory->getSections());
    }

    /**
     * Add a piece of data to the view.
     *
     * @return $this
     */
    public function with(string|array $key, mixed $value = null): static
    {
        if (is_array($key)) {
            $this->data = array_merge($this->data, $key);
        } else {
            $this->data[$key] = $value;
        }

        return $this;
    }

    /**
     * Add a view instance to the view data.
     *
     * @param array<string, mixed> $data
     * @return $this
     */
    public function nest(string $key, string $view, array $data = []): static
    {
        // @phpstan-ignore argument.type (the application names the nested view)
        return $this->with($key, $this->factory->make($view, $data));
    }

    /**
     * Add validation errors to the view.
     *
     * @return $this
     */
    public function withErrors(MessageProvider|array|string $provider, string $bag = 'default'): static
    {
        $existing = $this->data['errors'] ?? $this->factory->shared('errors');
        $errors = $existing instanceof ViewErrorBag ? clone $existing : new ViewErrorBag;

        return $this->with('errors', $errors->put($bag, $this->formatErrors($provider)));
    }

    /**
     * Parse the given errors into an appropriate value.
     *
     * @param array<array-key, mixed>|MessageProvider|string $provider
     */
    protected function formatErrors(MessageProvider|array|string $provider): MessageBagContract
    {
        return $provider instanceof MessageProvider
            ? $provider->getMessageBag()
            : new MessageBag((array) $provider);
    }

    /**
     * Get the name of the view.
     */
    public function name(): string
    {
        return $this->getName();
    }

    /**
     * Get the name of the view.
     */
    public function getName(): string
    {
        return $this->view;
    }

    /**
     * Get the array of view data.
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * Get the path to the view file.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Set the path to the view.
     */
    public function setPath(string $path): void
    {
        $this->path = $path;
    }

    /**
     * Get the view factory instance.
     */
    public function getFactory(): Factory
    {
        return $this->factory;
    }

    /**
     * Get the view's rendering engine.
     */
    public function getEngine(): Engine
    {
        return $this->engine;
    }

    /**
     * Determine if a piece of data is bound.
     */
    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->data);
    }

    /**
     * Get a piece of bound data to the view.
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->data[$offset];
    }

    /**
     * Set a piece of data on the view.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        // @phpstan-ignore argument.type (a view value is not appended to)
        $this->with($offset, $value);
    }

    /**
     * Unset a piece of data from the view.
     */
    public function offsetUnset(mixed $offset): void
    {
        unset($this->data[$offset]);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Get a piece of data from the view.
     */
    public function &__get(string $key): mixed
    {
        return $this->data[$key];
    }

    /**
     * Set a piece of data on the view.
     */
    public function __set(string $key, mixed $value): void
    {
        $this->with($key, $value);
    }

    /**
     * Check if a piece of data is bound to the view.
     */
    public function __isset(string $key): bool
    {
        return isset($this->data[$key]);
    }

    /**
     * Remove a piece of bound data from the view.
     */
    public function __unset(string $key): void
    {
        unset($this->data[$key]);
    }

    /**
     * Dynamically bind parameters to the view.
     *
     * @param array<array-key, mixed> $parameters
     * @return static
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (! str_starts_with($method, 'with')) {
            throw new BadMethodCallException(sprintf(
                'Method %s::%s does not exist.',
                static::class,
                $method
            ));
        }

        return $this->with(Str::camel(substr($method, 4)), $parameters[0]);
    }

    /**
     * Get content as a string of HTML.
     *
     * @throws Throwable
     */
    public function toHtml(): string
    {
        return $this->render();
    }

    /**
     * Get the string contents of the view.
     *
     * @throws Throwable
     */
    public function __toString(): string
    {
        return $this->render();
    }
}
