<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Broadcasters;

readonly class AuthorizedChannel
{
    /**
     * Create a new authorized channel descriptor.
     */
    public function __construct(
        public string $channel,
        public bool $global = false,
    ) {
    }
}
