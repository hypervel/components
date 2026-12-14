<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Notifications;

use UnitEnum;

interface Factory extends Dispatcher
{
    /**
     * Get a channel instance by name.
     */
    public function channel(UnitEnum|string|null $name = null): mixed;
}
