<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Bus\Events\BatchDispatched;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;

use function array_merge;

class BatchWatcher extends Watcher
{
    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $app->make(Dispatcher::class)
            ->listen(BatchDispatched::class, [$this, 'recordBatch']);
    }

    /**
     * Record a batch being dispatched.
     */
    public function recordBatch(BatchDispatched $event): ?IncomingEntry
    {
        if (! Telescope::isRecording()) {
            return null;
        }

        $content = array_merge($event->batch->toArray(), [
            'queue' => $event->batch->options['queue'] ?? 'default',
            'connection' => $event->batch->options['connection'] ?? 'default',
            'allowsFailures' => $event->batch->allowsFailures(),
        ]);

        Telescope::recordBatch(
            $entry = IncomingEntry::make(
                $content,
                $event->batch->id
            )->withFamilyHash($event->batch->id)
        );

        return $entry;
    }
}
