<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Support\Arr;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\JsonNormalizer;
use Hypervel\Telescope\Telescope;
use Psr\Log\LogLevel;
use Stringable;
use Throwable;

use function array_key_exists;
use function array_replace;
use function is_scalar;
use function str_contains;
use function strtr;

class LogWatcher extends Watcher
{
    /**
     * The available log level priorities.
     */
    protected const array PRIORITIES = [
        LogLevel::DEBUG => 100,
        LogLevel::INFO => 200,
        LogLevel::NOTICE => 250,
        LogLevel::WARNING => 300,
        LogLevel::ERROR => 400,
        LogLevel::CRITICAL => 500,
        LogLevel::ALERT => 550,
        LogLevel::EMERGENCY => 600,
    ];

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $app->make(Dispatcher::class)
            ->listen(MessageLogged::class, [$this, 'recordLog']);
    }

    /**
     * Record a message was logged.
     */
    public function recordLog(MessageLogged $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        $context = Arr::except($event->context, ['telescope']);
        $message = $event->message;
        $interpolate = str_contains($message, '{');
        $snapshots = [];
        if ($interpolate) {
            foreach ($context as $key => $value) {
                if ($value instanceof Stringable && $key !== 'url' && ! self::isHiddenField($key)
                    && str_contains($message, '{' . $key . '}')) {
                    $snapshots[$key] = JsonNormalizer::normalize($value);
                }
            }
        }

        $masked = self::hideParameters($snapshots === [] ? $context : array_replace($context, $snapshots));
        if ($interpolate) {
            $replace = [];
            foreach ($masked as $key => $value) {
                // An object's text could reintroduce a field masked in its snapshot.
                if (array_key_exists($key, $snapshots) && $value === $snapshots[$key] && $value !== Telescope::PURGED_VALUE) {
                    $replace['{' . $key . '}'] = $context[$key];
                } elseif (is_scalar($value)) {
                    $replace['{' . $key . '}'] = $value;
                }
            }
            $message = strtr($message, $replace);
        }

        $content = [
            'level' => $event->level,
            'message' => $message,
            'context' => $masked,
        ];

        if ($event->extra) {
            $content['extra'] = self::hideParameters($event->extra);
        }

        Telescope::recordLog(
            IncomingEntry::make($content)->tags($this->tags($event))
        );
    }

    /**
     * Extract tags from the given event.
     *
     * @return array<array-key, string>
     */
    private function tags(MessageLogged $event): array
    {
        return $event->context['telescope'] ?? [];
    }

    /**
     * Determine if the event should be ignored.
     */
    private function shouldIgnore(mixed $event): bool
    {
        if (isset($event->context['exception']) && $event->context['exception'] instanceof Throwable) {
            return true;
        }

        $minimumTelescopeLogLevel = static::PRIORITIES[$this->options['level'] ?? 'debug']
            ?? static::PRIORITIES[LogLevel::DEBUG];

        $eventLogLevel = static::PRIORITIES[$event->level]
            ?? static::PRIORITIES[LogLevel::DEBUG];

        return $eventLogLevel < $minimumTelescopeLogLevel;
    }
}
