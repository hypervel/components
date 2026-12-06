<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use Closure;
use Hypervel\Contracts\Events\Dispatcher;
use SensitiveParameter;

trait DispatchesSshEvents
{
    protected ?Dispatcher $events = null;

    /**
     * Set the event dispatcher.
     */
    protected function setEventDispatcher(?Dispatcher $events): static
    {
        $this->events = $events;

        return $this;
    }

    /**
     * Dispatch an SSH event only if listeners are registered.
     *
     * @param Closure(): object $event
     */
    protected function dispatchIfListening(string $eventClass, #[SensitiveParameter] Closure $event): void
    {
        if (! $this->events?->hasListeners($eventClass)) {
            return;
        }

        $this->events->dispatch($event());
    }
}
