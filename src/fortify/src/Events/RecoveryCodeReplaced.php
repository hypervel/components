<?php

declare(strict_types=1);

namespace Hypervel\Fortify\Events;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Foundation\Events\Dispatchable;
use Hypervel\Queue\SerializesModels;
use SensitiveParameter;

class RecoveryCodeReplaced
{
    use Dispatchable;
    use SerializesModels;

    /**
     * Create a new event instance.
     */
    public function __construct(
        public Authenticatable $user,
        #[SensitiveParameter]
        public string $code,
    ) {
    }
}
