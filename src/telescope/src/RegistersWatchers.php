<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Attributes\BootOrTestsOnly;

use function get_class;
use function in_array;
use function is_array;
use function is_string;

trait RegistersWatchers
{
    /**
     * The class names of the registered watchers.
     *
     * @var list<class-string>
     */
    protected static array $watchers = [];

    /**
     * Determine if a given watcher has been registered.
     */
    public static function hasWatcher(string $class): bool
    {
        return in_array($class, static::$watchers, true);
    }

    /**
     * Flush the registered watchers.
     *
     * Clears the worker-wide watcher registry; runtime use can cause later
     * watcher checks to diverge from already-registered listeners.
     */
    #[BootOrTestsOnly]
    public static function flushWatchers(): void
    {
        static::$watchers = [];
    }

    /**
     * Register the configured Telescope watchers.
     */
    protected static function registerWatchers(Application $app): void
    {
        foreach (config()->array('telescope.watchers') as $key => $watcher) {
            if (is_string($key) && $watcher === false) {
                continue;
            }

            if (is_array($watcher) && ! ($watcher['enabled'] ?? true)) {
                continue;
            }

            $watcher = $app->make(is_string($key) ? $key : $watcher)
                ->setOptions(is_array($watcher) ? $watcher : []);

            static::$watchers[] = get_class($watcher);

            $watcher->register($app);
        }
    }
}
