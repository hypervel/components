<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Redis\Events\CommandExecuted;
use Hypervel\Redis\RedisQueryTextFormatter;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Redactor;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function in_array;
use function number_format;
use function strtolower;

class RedisWatcher extends Watcher
{
    /**
     * Indicates if the redis event is enabled.
     */
    protected static bool $eventsEnabled = false;

    /** @param array<string, mixed> $options */
    public function __construct(
        Redactor $redactor,
        private readonly RedisQueryTextFormatter $formatter,
        array $options = [],
    ) {
        parent::__construct($redactor, $options);
    }

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        if (! static::$eventsEnabled || ! $app->bound('redis')) {
            return;
        }

        $app->make(Dispatcher::class)
            ->listen(CommandExecuted::class, [$this, 'recordCommand']);
    }

    /**
     * Enable Redis events.
     *
     * Applies a worker-wide Redis event override, refreshes existing mismatched
     * pools, and sets a static flag; runtime use races across coroutines.
     */
    #[BootOnly]
    public static function enableRedisEvents(Application $app): void
    {
        $app->make(RedisFactory::class)->enableEvents();

        static::$eventsEnabled = true;
    }

    /**
     * Record a Redis command was executed.
     */
    public function recordCommand(CommandExecuted $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        Telescope::recordRedis(IncomingEntry::make([
            'connection' => $event->connectionName,
            'command' => $this->formatter->format($event->command, $event->parameters),
            'time' => number_format($event->time, 2, '.', ''),
        ]));
    }

    /**
     * Determine if the event should be ignored.
     */
    private function shouldIgnore(CommandExecuted $event): bool
    {
        return in_array(strtolower($event->command), ['pipeline', 'multi'], true);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$eventsEnabled = false;
    }
}
