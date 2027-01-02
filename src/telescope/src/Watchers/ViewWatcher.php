<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\View\Factory as ViewFactoryContract;
use Hypervel\Contracts\View\View as ViewContract;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\View\Factory;
use ReflectionFunction;

use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function str_starts_with;
use function strlen;
use function substr;

class ViewWatcher extends Watcher
{
    use FormatsClosure;

    private Application $application;

    protected Dispatcher $events;

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $this->application = $app;
        $this->events = $app->make(Dispatcher::class);

        $app->make(Factory::class)
            ->observeRendering([$this, 'recordRenderedView']);
    }

    /**
     * Record a rendered view.
     */
    public function recordRenderedView(ViewContract $view): void
    {
        if (! Telescope::isRecording()) {
            return;
        }

        Telescope::recordView(IncomingEntry::make(array_filter([
            'name' => $view->name(),
            'path' => $this->extractPath($view),
            'data' => $this->extractKeysFromData($view),
            'composers' => $this->formatComposers($view),
        ])));
    }

    /**
     * Extract the path from the given view.
     */
    protected function extractPath(ViewContract $view): string
    {
        $path = $view->getPath();

        $projectPath = $this->application->projectPath();
        if (str_starts_with($path, $projectPath . DIRECTORY_SEPARATOR)) {
            return substr($path, strlen($projectPath));
        }

        return $path;
    }

    /**
     * Extract the keys from the given view in array form.
     *
     * @return list<string>
     */
    protected function extractKeysFromData(ViewContract $view): array
    {
        return array_keys(array_diff_key($view->getData(), ['app' => true, '__env' => true, 'obLevel' => true, 'errors' => true]));
    }

    /**
     * Format the view's composers and creators.
     *
     * @return list<array{name: string, type: string}>
     */
    protected function formatComposers(ViewContract $view): array
    {
        return Collection::make([
            'composing: ' . $view->name(),
            'creating: ' . $view->name(),
        ])->map(function ($event) {
            return $this->getComposersForEvent($event)
                ->map(function ($composer) use ($event) {
                    return [
                        'name' => $composer,
                        'type' => Str::startsWith($event, 'creating:') ? 'creator' : 'composer',
                    ];
                });
        })->collapse()->values()->all();
    }

    /**
     * Get all view composers for the given event.
     *
     * @return Collection<int, string>
     */
    protected function getComposersForEvent(string $eventName): Collection
    {
        return Collection::make($this->events->getListeners($eventName))
            ->map(function ($listener) {
                return (new ReflectionFunction($listener))->getStaticVariables();
            })->reject(function ($variables) {
                // The dispatcher wraps every listener in a Closure. Only wrappers that captured a
                // Closure hold composer metadata; string and array listeners hold none.
                return ! $variables['listener'] instanceof Closure;
            })->map(function ($variables) {
                $closure = new ReflectionFunction($listener = $variables['listener']);

                if ($this->isWildcardViewComposer($variables, $closure)) {
                    $closure = new ReflectionFunction($listener = $closure->getStaticVariables()['callback']);
                }

                if ($this->isViewComposerClosure($closure)) {
                    return $closure->getStaticVariables()['class'] . '@' . $closure->getStaticVariables()['method'];
                }

                return $this->formatClosureListener($listener);
            });
    }

    /**
     * Determine if the composer is wrapped for a wildcard event.
     *
     * @param array<string, mixed> $variables
     */
    protected function isWildcardViewComposer(array $variables, ReflectionFunction $closure): bool
    {
        return $variables['wildcard'] && array_key_exists('callback', $closure->getStaticVariables());
    }

    /**
     * Determine if the closure is a class-based view composer.
     */
    protected function isViewComposerClosure(ReflectionFunction $closure): bool
    {
        $scope = $closure->getClosureScopeClass();

        return $scope !== null
            && $scope->implementsInterface(ViewFactoryContract::class)
            && array_key_exists('class', $closure->getStaticVariables());
    }
}
