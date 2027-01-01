<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Support\Providers;

use Hypervel\Auth\Events\Registered;
use Hypervel\Auth\Listeners\SendEmailVerificationNotification;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Support\Arr;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\ServiceProvider;

use function array_merge_recursive;
use function array_unique;
use function Hypervel\Filesystem\glob_paths;
use function Hypervel\Filesystem\glob_quote_prefix;
use function in_array;
use function is_dir;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     *
     * @var array<string, array<int, string>>
     */
    protected array $listen = [];

    /**
     * The subscribers to register.
     *
     * @var array<int, object|string>
     */
    protected array $subscribe = [];

    /**
     * The model observers to register.
     *
     * @var array<string, array<int, object|string>|object|string>
     */
    protected array $observers = [];

    /**
     * Register the application's event listeners.
     */
    public function register(): void
    {
        $this->booting(function () {
            $dispatcher = $this->app->make('events');

            foreach ($this->getEvents() as $event => $listeners) {
                foreach (array_unique($listeners, SORT_REGULAR) as $listener) {
                    $dispatcher->listen($event, $listener);
                }
            }

            foreach ($this->subscribe as $subscriber) {
                $dispatcher->subscribe($subscriber);
            }

            foreach ($this->observers as $model => $observers) {
                $model::observe($observers);
            }
        });

        $this->booted(function () {
            $this->configureEmailVerification();
        });
    }

    /**
     * Boot any application services.
     */
    public function boot(): void
    {
    }

    /**
     * Get the events and handlers.
     *
     * @return array<string, array<int, string>>
     */
    public function listens(): array
    {
        return $this->listen;
    }

    /**
     * Get the discovered events and listeners for the application.
     *
     * @return array<string, array<int, string>>
     */
    public function getEvents(): array
    {
        if ($this->app->eventsAreCached()) {
            $cache = require $this->app->getCachedEventsPath();

            return $cache[$this::class] ?? [];
        }

        return array_merge_recursive(
            $this->shouldDiscoverEvents() ? $this->discoverEvents() : [],
            $this->listens()
        );
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return $this::class === __CLASS__ && $this->app->make(DiscoverEvents::class)->enabled;
    }

    /**
     * Discover the events and listeners for the application.
     *
     * @return array<string, array<int, string>>
     */
    public function discoverEvents(): array
    {
        return (new LazyCollection($this->discoverEventsWithin()))
            ->flatMap(function ($directory) {
                return is_dir($directory) ? [$directory] : glob_paths(
                    glob_quote_prefix($directory, $this->app->path(), $this->app->basePath()),
                    GLOB_ONLYDIR
                );
            })
            ->pipe(fn ($directories) => $this->app->make(DiscoverEvents::class)->within($directories->all()));
    }

    /** @return iterable<int, string> */
    protected function discoverEventsWithin(): iterable
    {
        return $this->app->make(DiscoverEvents::class)->paths();
    }

    /**
     * Configure the proper event listeners for email verification.
     */
    protected function configureEmailVerification(): void
    {
        if (! isset($this->listen[Registered::class])
            || ! in_array(SendEmailVerificationNotification::class, Arr::wrap($this->listen[Registered::class]), true)) {
            $this->app->make('events')->listen(Registered::class, SendEmailVerificationNotification::class);
        }
    }
}
