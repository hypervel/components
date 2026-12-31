<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\KeyForgotten;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Queue\Queue;
use Hypervel\Support\Redactor;
use Hypervel\Support\Str;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function array_merge;

class CacheWatcher extends Watcher
{
    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $event = $app->make(Dispatcher::class);

        $event->listen(CacheHit::class, [$this, 'recordCacheHit']);
        $event->listen(CacheMissed::class, [$this, 'recordCacheMissed']);
        $event->listen(KeyWritten::class, [$this, 'recordKeyWritten']);
        $event->listen(KeyForgotten::class, [$this, 'recordKeyForgotten']);
    }

    /**
     * Record a cache key was found.
     */
    public function recordCacheHit(CacheHit $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        Telescope::recordCache(IncomingEntry::make([
            'type' => 'hit',
            'key' => $event->key,
            'value' => $this->formatValue($event),
        ]));
    }

    /**
     * Record a missing cache key.
     */
    public function recordCacheMissed(CacheMissed $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        Telescope::recordCache(IncomingEntry::make([
            'type' => 'missed',
            'key' => $event->key,
        ]));
    }

    /**
     * Record a cache key was updated.
     */
    public function recordKeyWritten(KeyWritten $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        Telescope::recordCache(IncomingEntry::make([
            'type' => 'set',
            'key' => $event->key,
            'value' => $this->formatValue($event),
            'expiration' => $this->formatExpiration($event),
        ]));
    }

    /**
     * Record a cache key was forgotten / removed.
     */
    public function recordKeyForgotten(KeyForgotten $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        Telescope::recordCache(IncomingEntry::make([
            'type' => 'forget',
            'key' => $event->key,
        ]));
    }

    /**
     * Determine the value of an event.
     */
    private function formatValue(mixed $event): mixed
    {
        return $this->shouldHideValue($event) ? Redactor::REDACTED : $this->redactor->snapshot($event->value, $event->key);
    }

    /**
     * Determine if the event value should be ignored.
     */
    private function shouldHideValue(mixed $event): bool
    {
        return Str::is(
            $this->options['hidden'] ?? [],
            $event->key
        );
    }

    protected function formatExpiration(KeyWritten $event): ?int
    {
        return $event->seconds;
    }

    /**
     * Determine if the event should be ignored.
     */
    private function shouldIgnore(mixed $event): bool
    {
        return Str::is(array_merge($this->options['ignore'] ?? [], [
            Queue::protocol()->restartSignalKey,
            'framework/schedule*',
            'telescope:*',
        ]), $event->key);
    }
}
