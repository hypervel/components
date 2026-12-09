<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting;

use Hypervel\Support\Arr;
use UnitEnum;

use function array_map;
use function Hypervel\Support\enum_value;
use function is_null;

trait InteractsWithBroadcasting
{
    /**
     * The broadcaster connection to use to broadcast the event.
     *
     * @var array<int, null|string>
     */
    protected array $broadcastConnection = [null];

    /**
     * Broadcast the event using a specific broadcaster.
     *
     * @param null|array<int, null|string|UnitEnum>|string|UnitEnum $connection
     * @return $this
     */
    public function broadcastVia(UnitEnum|array|string|null $connection = null): static
    {
        $this->broadcastConnection = is_null($connection)
            ? [null]
            : array_map(
                fn ($value) => $value instanceof UnitEnum ? (string) enum_value($value) : $value,
                Arr::wrap($connection)
            );

        return $this;
    }

    /**
     * Get the broadcaster connections the event should be broadcast on.
     *
     * @return array<int, null|string>
     */
    public function broadcastConnections(): array
    {
        return $this->broadcastConnection;
    }
}
