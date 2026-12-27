<?php

declare(strict_types=1);

namespace Hypervel\Database\Events;

use Hypervel\Contracts\Events\ShouldNotBeDeferred;

/**
 * Event::defer() must deliver this event immediately because the pool may hand the
 * connection to another borrower before the deferred closure ends.
 */
class ConnectionEstablished extends ConnectionEvent implements ShouldNotBeDeferred
{
}
