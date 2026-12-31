<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Redactor;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\RecordingState;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Telescope\Telescope;
use Throwable;

use function array_filter;
use function get_class;
use function in_array;
use function is_subclass_of;
use function strstr;

class ModelWatcher extends Watcher
{
    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $app->make(Dispatcher::class)
            ->observe($this->options['events'] ?? 'eloquent.*', [$this, 'recordAction']);
    }

    /**
     * Record an action.
     *
     * @param string $event The event name (e.g., "eloquent.created: App\Models\User")
     * @param array<array-key, mixed> $data The wildcard listener payload
     */
    public function recordAction(string $event, array $data): void
    {
        if (! isset($data[0]) || ! $data[0] instanceof Model) {
            return;
        }

        if (! Telescope::isRecording()) {
            return;
        }

        $action = match (strstr($event, ':', true)) {
            'eloquent.retrieved' => 'retrieved',
            'eloquent.created' => 'created',
            'eloquent.updated' => 'updated',
            'eloquent.restored' => 'restored',
            'eloquent.deleted' => 'deleted',
            default => null,
        };

        if ($action === null) {
            return;
        }

        if ($action === 'retrieved') {
            $this->recordHydrations($data[0]);

            return;
        }

        $modelClass = $this->redactor->model($data[0]);

        $values = $data[0]->getChanges();
        $changes = [];
        if ($values !== []) {
            $hidden = $data[0]->getHidden();
            $visible = $data[0]->getVisible();
            foreach ($values as $key => $value) {
                if (in_array($key, $hidden, true) || ($visible !== [] && ! in_array($key, $visible, true))) {
                    $changes[$key] = Redactor::REDACTED;
                } else {
                    $changes[$key] = $this->redactor->snapshot($value, $key);
                }
            }
        }

        Telescope::recordModelEvent(IncomingEntry::make(array_filter([
            'action' => $action,
            'model' => $modelClass,
            'changes' => empty($changes) ? null : $changes,
        ]))->tags([$modelClass]));
    }

    /**
     * Get all hydration entries.
     *
     * @return array<string, IncomingEntry>
     */
    public function getHydrations(): array
    {
        return RecordingState::existing()->hydrations ?? [];
    }

    /**
     * Get a hydration entry for the given model class.
     */
    public function getHydration(string $modelClass): ?IncomingEntry
    {
        return $this->getHydrations()[$modelClass] ?? null;
    }

    /**
     * Update the hydration entry for the given model class.
     */
    public function updateHydration(string $modelClass, IncomingEntry $entry): void
    {
        RecordingState::current()->hydrations[$modelClass] = $entry;
    }

    /**
     * Record model hydrations.
     */
    public function recordHydrations(Model $data): void
    {
        if (! ($this->options['hydrations'] ?? false)
            || ! Telescope::isRecording()
            || RecordingState::existing()?->processingEntry
            || ! $this->shouldRecordHydration($modelClass = get_class($data))
        ) {
            return;
        }

        if ($entry = $this->getHydration($modelClass)) {
            ++$entry->content['count'];

            return;
        }

        $entry = IncomingEntry::make([
            'action' => 'retrieved',
            'model' => $modelClass,
            'count' => 1,
        ])->tags([$modelClass]);

        $this->updateHydration($modelClass, $entry);

        try {
            Telescope::recordModelEvent($entry);
        } catch (Throwable $exception) {
            // A filter can fail before queueing, but afterRecording can fail after it.
            $state = RecordingState::existing();

            if ($state !== null
                && ($state->hydrations[$modelClass] ?? null) === $entry
                && ! in_array($entry, $state->entries, true)
            ) {
                unset($state->hydrations[$modelClass]);
            }

            throw $exception;
        }
    }

    /**
     * Flush the cached entries.
     */
    public function flushHydrations(): void
    {
        if ($state = RecordingState::existing()) {
            $state->hydrations = [];
        }
    }

    /**
     * Determine if the hydration should be recorded for the model class.
     */
    private function shouldRecordHydration(string $modelClass): bool
    {
        foreach ($this->options['ignore'] ?? [EntryModel::class] as $class) {
            if ($modelClass === $class || is_subclass_of($modelClass, $class)) {
                return false;
            }
        }

        return true;
    }
}
