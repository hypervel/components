<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Telescope\ExceptionContext;
use Hypervel\Telescope\ExtractTags;
use Hypervel\Telescope\IncomingExceptionEntry;
use Hypervel\Telescope\Telescope;
use Throwable;

use function array_merge;
use function get_class;

class ExceptionWatcher extends Watcher
{
    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $app->make(Dispatcher::class)
            ->listen(MessageLogged::class, [$this, 'recordException']);
    }

    /**
     * Record an exception was logged.
     */
    public function recordException(MessageLogged $event): void
    {
        if (! Telescope::isRecording() || $this->shouldIgnore($event)) {
            return;
        }

        $exception = $event->context['exception'];

        $trace = Collection::make($exception->getTrace())->map(function ($item) {
            return Arr::only($item, ['file', 'line']);
        })->all();

        $content = [
            'class' => get_class($exception),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'message' => $exception->getMessage(),
            'context' => transform(Arr::except($event->context, ['exception', 'telescope']), function ($context) {
                return ! empty($context) ? $context : null;
            }),
            'trace' => $trace,
            'line_preview' => ExceptionContext::get($exception),
        ];

        if ($event->extra) {
            $content['extra'] = $event->extra;
        }

        Telescope::recordException(
            IncomingExceptionEntry::make($exception, $content)->tags($this->tags($event))
        );
    }

    /**
     * Extract the tags for the given event.
     *
     * @return array<array-key, string>
     */
    protected function tags(MessageLogged $event): array
    {
        return array_merge(
            ExtractTags::from($event->context['exception']),
            $event->context['telescope'] ?? []
        );
    }

    /**
     * Determine if the event should be ignored.
     *
     * @phpstan-assert-if-false array{exception: Throwable, ...} $event->context
     */
    private function shouldIgnore(mixed $event): bool
    {
        return ! isset($event->context['exception'])
            || ! $event->context['exception'] instanceof Throwable;
    }
}
