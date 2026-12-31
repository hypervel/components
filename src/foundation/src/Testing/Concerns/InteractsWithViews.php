<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Testing\TestComponent;
use Hypervel\Testing\TestView;
use Hypervel\View\Component;
use Hypervel\View\Factory;

trait InteractsWithViews
{
    /**
     * Create a new TestView from the given view.
     *
     * @param view-string $view
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     */
    protected function view(string $view, Arrayable|array $data = []): TestView
    {
        return new TestView($this->app->make(ViewFactory::class)->make($view, $data));
    }

    /**
     * Render the contents of the given Blade template string.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     */
    protected function blade(string $template, Arrayable|array $data = []): TestView
    {
        return $this->app->make(Factory::class)->withTemporaryView(
            $template,
            $data,
            static fn (ViewContract $view): TestView => new TestView($view),
        );
    }

    /**
     * Render the given view component.
     *
     * @template TComponent of Component
     *
     * @param class-string<TComponent> $componentClass
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     * @return TestComponent<TComponent>
     */
    protected function component(string $componentClass, Arrayable|array $data = []): TestComponent
    {
        $data = $data instanceof Arrayable ? $data->toArray() : $data;

        $component = $this->app->make($componentClass, $data);

        return new TestComponent($component, $this->app->make(Factory::class)->renderComponentInstance($component));
    }

    /**
     * Populate the shared view error bag with the given errors.
     *
     * @param array<array-key, array<array-key, string>|Arrayable<array<array-key, string>>|string> $errors
     * @return $this
     */
    protected function withViewErrors(array $errors, string $key = 'default'): static
    {
        $this->app->make(ViewFactory::class)->share('errors', (new ViewErrorBag)->put($key, new MessageBag($errors)));

        return $this;
    }
}
