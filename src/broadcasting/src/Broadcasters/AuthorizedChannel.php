<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting\Broadcasters;

use Closure;

readonly class AuthorizedChannel
{
    /**
     * Create a new authorized channel descriptor.
     *
     * @param null|Closure(mixed): bool $authorizeUser
     */
    public function __construct(
        public string $channel,
        public bool $global = false,
        public ?Closure $authorizeUser = null,
    ) {
    }
}
