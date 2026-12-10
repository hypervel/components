<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Support\Providers;

use Hypervel\Auth\Events\Registered;
use Hypervel\Auth\Listeners\SendEmailVerificationNotification;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\ServiceProvider;

use function array_merge;
use function array_unique;
use function get_class;
use function glob;
use function Hypervel\Filesystem\glob_quote_prefix;
use function in_array;
use function is_dir;
use function is_string;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     *
     * @var array<array-key, array<int, string>>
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
     * Indicates if events should be discovered.
     */
    protected static bool $shouldDiscoverEvents = true;

    /**
     * The configured event discovery paths.
     *
     * @var null|iterable<int, string>
     */
    protected static ?iterable $eventDiscoveryPaths = null;

    /**
     * Register the application's event listeners.
     */
    public function register(): void
    {
        $this->booting(function () {
            $events = $this->getEvents();

            foreach ($events as $event => $listeners) {
                foreach (array_unique($listeners, SORT_REGULAR) as $listener) {
                    Event::listen((string) $event, $listener);
                }
            }

            foreach ($this->subscribe as $subscriber) {
                Event::subscribe($subscriber);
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
     * @return array<array-key, array<int, string>>
     */
    public function listens(): array
    {
        return $this->listen;
    }

    /**
     * Get the discovered events and listeners for the application.
     *
     * @return array<array-key, array<int, string>>
     */
    public function getEvents(): array
    {
        if ($this->app->eventsAreCached()) {
            $cache = require $this->app->getCachedEventsPath();

            return $cache[get_class($this)] ?? [];
        }
        $events = $this->discoveredEvents();

        // array_merge_recursive() renumbers numeric event names, so merge each event's listeners by key.
        foreach ($this->listens() as $event => $listeners) {
            $events[$event] = array_merge($events[$event] ?? [], $listeners);
        }

        return $events;
    }

    /**
     * Get the discovered events for the application.
     *
     * @return array<string, array<int, string>>
     */
    protected function discoveredEvents(): array
    {
        return $this->shouldDiscoverEvents()
            ? $this->discoverEvents()
            : [];
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return get_class($this) === __CLASS__ && static::$shouldDiscoverEvents === true;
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
                return is_dir($directory) ? [$directory] : glob(
                    glob_quote_prefix($directory, $this->app->path(), $this->app->basePath()),
                    GLOB_ONLYDIR
                );
            })
            ->pipe(fn ($directories) => DiscoverEvents::within(
                $directories->all(),
                $this->eventDiscoveryBasePath(),
            ));
    }

    /**
     * Get the listener directories that should be used to discover events.
     *
     * @return iterable<int, string>
     */
    protected function discoverEventsWithin(): iterable
    {
        return static::$eventDiscoveryPaths ?: [
            $this->app->path('Listeners'),
        ];
    }

    /**
     * Add the given event discovery paths to the application's event discovery paths.
     *
     * The path list persists in a static property used during provider boot;
     * runtime use has no effect on already-discovered events.
     *
     * @param iterable<int, string>|string $paths
     */
    #[BootOnly]
    public static function addEventDiscoveryPaths(iterable|string $paths): void
    {
        static::$eventDiscoveryPaths = (new LazyCollection(static::$eventDiscoveryPaths))
            ->merge(is_string($paths) ? [$paths] : $paths)
            ->unique()
            ->values();
    }

    /**
     * Set the globally configured event discovery paths.
     *
     * The path list persists in a static property used during provider boot;
     * runtime use has no effect on already-discovered events.
     *
     * @param iterable<int, string> $paths
     */
    #[BootOnly]
    public static function setEventDiscoveryPaths(iterable $paths): void
    {
        static::$eventDiscoveryPaths = $paths;
    }

    /**
     * Get the base path to be used during event discovery.
     */
    protected function eventDiscoveryBasePath(): string
    {
        return base_path();
    }

    /**
     * Disable event discovery for the application.
     *
     * The flag persists in a static property used during provider boot;
     * runtime use has no effect on already-discovered events.
     */
    #[BootOnly]
    public static function disableEventDiscovery(): void
    {
        static::$shouldDiscoverEvents = false;
    }

    /**
     * Configure the proper event listeners for email verification.
     */
    protected function configureEmailVerification(): void
    {
        if (! isset($this->listen[Registered::class])
            || ! in_array(SendEmailVerificationNotification::class, Arr::wrap($this->listen[Registered::class]), true)) {
            Event::listen(Registered::class, SendEmailVerificationNotification::class);
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$shouldDiscoverEvents = true;
        static::$eventDiscoveryPaths = null;
    }
}
