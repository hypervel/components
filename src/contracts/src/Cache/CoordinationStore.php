<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

/** A shared store with atomic timed adds and locks across participating processes. */
interface CoordinationStore extends Store, LockProvider
{
}
