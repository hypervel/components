<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Cache\Concerns\ReadsCacheEntries;
use Hypervel\Contracts\Events\Dispatcher;
use UnitEnum;

final class ReplicaCacheReader
{
    use ReadsCacheEntries {
        getRaw as private;
        manyRaw as private;
    }

    private ?Dispatcher $events {
        get => $this->repository->getEventDispatcher();
    }

    /** @internal */
    public function __construct(
        private readonly Repository $repository,
        private readonly ReplicaStore $store,
    ) {
    }

    public function get(UnitEnum|string $key, mixed $default = null): mixed
    {
        return StoredValue::unwrap($this->getRaw($key)) ?? value($default);
    }

    private function getName(): ?string
    {
        return $this->repository->getName();
    }

    private function event(object $event): void
    {
        $this->events?->dispatch($event);
    }

    private function handleIncompleteClass(string $key, mixed $value): mixed
    {
        return $this->repository->handleIncompleteClass($key, $value);
    }
}
