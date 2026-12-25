<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Support\Providers;

use Closure;
use Hypervel\Auth\Events\Registered;
use Hypervel\Auth\Listeners\SendEmailVerificationNotification;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Support\ServiceProvider;

use function array_merge_recursive;
use function array_unique;
use function array_values;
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
     * The event discovery paths added to the configured or default paths.
     *
     * @var array<int, string>
     */
    protected static array $addedEventDiscoveryPaths = [];

    /**
     * The events discovered by this provider, if discovery has run.
     *
     * @var null|array<string, array<int, string>>
     */
    protected ?array $lastDiscoveredEvents = null;

    /**
     * The callback that should be used to resolve the discovered events instead of scanning the discovery paths.
     *
     * @var null|(Closure(static): (null|array<string, array<int, string>>))
     */
    protected static ?Closure $alwaysUseDiscoveredEvents = null;

    /**
     * Register the application's event listeners.
     */
    public function register(): void
    {
        $this->booting(function () {
            $events = $this->getEvents();

            foreach ($events as $event => $listeners) {
                foreach (array_unique($listeners, SORT_REGULAR) as $listener) {
                    Event::listen($event, $listener);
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
            $this->discoveredEvents(),
            $this->listens()
        );
    }

    /**
     * Get the discovered events for the application.
     *
     * @return array<string, array<int, string>>
     */
    protected function discoveredEvents(): array
    {
        if (! $this->shouldDiscoverEvents()) {
            return [];
        }

        if (static::$alwaysUseDiscoveredEvents !== null
            && ($events = (static::$alwaysUseDiscoveredEvents)($this)) !== null) {
            return $events;
        }

        return $this->lastDiscoveredEvents = $this->discoverEvents();
    }

    /**
     * Get the events this provider discovered in its discovery paths, or null if discovery has not run.
     *
     * @return null|array<string, array<int, string>>
     */
    public function lastDiscoveredEvents(): ?array
    {
        return $this->lastDiscoveredEvents;
    }

    /**
     * Resolve the discovered events using the given callback instead of scanning the discovery paths.
     *
     * The callback receives the provider and may return null to have it discover the events itself.
     *
     * The callback persists in a static property used during provider boot;
     * runtime use has no effect on already-discovered events.
     *
     * @param null|(Closure(static): (null|array<string, array<int, string>>)) $callback
     */
    #[BootOnly]
    public static function alwaysUseDiscoveredEvents(?Closure $callback): void
    {
        static::$alwaysUseDiscoveredEvents = $callback;
    }

    /**
     * Determine if events and listeners should be automatically discovered.
     */
    public function shouldDiscoverEvents(): bool
    {
        return $this::class === __CLASS__ && static::$shouldDiscoverEvents === true;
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
                return is_dir($directory) ? [$directory] : (glob(
                    glob_quote_prefix($directory, $this->app->path(), $this->app->basePath()),
                    GLOB_ONLYDIR
                ) ?: []);
            })
            ->pipe(fn ($directories) => DiscoverEvents::within(
                $directories->all(),
                $this->eventDiscoveryBasePath(),
            ));
    }

    /**
     * Get the listener directories that should be used to discover events.
     *
     * These are the configured paths, or the application's Listeners directory when
     * none are configured, followed by the added paths and the Listeners directory
     * of every enabled module.
     *
     * @return iterable<int, string>
     */
    protected function discoverEventsWithin(): iterable
    {
        $paths = [
            ...(static::$eventDiscoveryPaths ?: [$this->app->path('Listeners')]),
            ...static::$addedEventDiscoveryPaths,
        ];

        foreach ($this->app->make(ModuleRegistry::class)->enabled() as $module) {
            if (is_dir($path = $module->sourcePath('Listeners'))) {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Add the given event discovery paths to the application's event discovery paths.
     *
     * Unlike Laravel, the first call does not replace the application's default
     * Listeners directory.
     *
     * The path list persists in a static property used during provider boot;
     * runtime use has no effect on already-discovered events.
     *
     * @param iterable<int, string>|string $paths
     */
    #[BootOnly]
    public static function addEventDiscoveryPaths(iterable|string $paths): void
    {
        static::$addedEventDiscoveryPaths = [
            ...static::$addedEventDiscoveryPaths,
            ...(is_string($paths) ? [$paths] : $paths),
        ];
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
        static::$addedEventDiscoveryPaths = [];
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
        static::$addedEventDiscoveryPaths = [];
        static::$alwaysUseDiscoveredEvents = null;
    }
}
