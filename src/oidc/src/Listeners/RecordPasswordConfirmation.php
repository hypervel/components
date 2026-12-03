<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Listeners;

use Hypervel\Auth\Events\PasswordConfirmed;
use Hypervel\Oidc\AuthenticationContext;

class RecordPasswordConfirmation
{
    /**
     * Observe confirmations at the same session boundary used by password and passkey flows.
     */
    public function __construct(protected AuthenticationContext $authentication)
    {
    }

    /**
     * Replace previous assurance because generic confirmation does not identify its factors.
     */
    public function handle(PasswordConfirmed $event): void
    {
        $this->authentication->recordAuthentication($event->guard, $event->confirmedAt);
    }
}
