<?php

declare(strict_types=1);

namespace Hypervel\Auth\Events;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\MustVerifyEmail;
use Hypervel\Queue\SerializesModels;

class Verified
{
    use SerializesModels;

    /**
     * Create a new event instance.
     *
     * Explicit verification can also dispatch this event for authenticated users
     * that use the trait without implementing MustVerifyEmail.
     *
     * @param Authenticatable|MustVerifyEmail $user the verified user
     */
    public function __construct(
        public Authenticatable|MustVerifyEmail $user,
    ) {
    }
}
