<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Support\Facades\View as ViewFacade;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Testing\TestComponent;
use Hypervel\Testing\TestView;
use Hypervel\View\Component;
use RuntimeException;

use function file_put_contents;
use function in_array;
use function pathinfo;
use function rename;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

trait InteractsWithViews
{
    /**
     * Create a new TestView from the given view.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     */
    protected function view(string $view, Arrayable|array $data = []): TestView
    {
        // @phpstan-ignore argument.type (the test names the view)
        return new TestView(view($view, $data));
    }

    /**
     * Render the contents of the given Blade template string.
     *
     * @param array<string, mixed>|Arrayable<array<array-key, mixed>> $data
     */
    protected function blade(string $template, Arrayable|array $data = []): TestView
    {
        $tempDirectory = sys_get_temp_dir();

        if (! in_array($tempDirectory, ViewFacade::getFinder()->getPaths())) {
            ViewFacade::addLocation(sys_get_temp_dir());
        }

        $placeholder = @tempnam($tempDirectory, 'hypervel-blade');

        if ($placeholder === false) {
            throw new RuntimeException('Unable to create a temporary Blade view file.');
        }

        $tempFileInfo = pathinfo($placeholder);
        $tempFile = $tempFileInfo['dirname'] . '/' . $tempFileInfo['filename'] . '.blade.php';

        try {
            if (@file_put_contents($placeholder, $template) !== strlen($template)) {
                throw new RuntimeException('Unable to write the complete temporary Blade view.');
            }

            if (! @rename($placeholder, $tempFile)) {
                throw new RuntimeException("Unable to move the temporary Blade view to [{$tempFile}].");
            }

            // @phpstan-ignore argument.type (the temporary view was created above)
            return new TestView(view($tempFileInfo['filename'], $data));
        } finally {
            @unlink($placeholder);
            @unlink($tempFile);
        }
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

        $view = value($component->resolveView(), $data);

        $view = $view instanceof ViewContract
            ? $view->with($component->data())
            : view($view, $component->data());

        return new TestComponent($component, $view);
    }

    /**
     * Populate the shared view error bag with the given errors.
     *
     * @param array<array-key, array<array-key, string>|Arrayable<array<array-key, string>>|string> $errors
     * @return $this
     */
    protected function withViewErrors(array $errors, string $key = 'default'): static
    {
        ViewFacade::share('errors', (new ViewErrorBag)->put($key, new MessageBag($errors)));

        return $this;
    }
}
