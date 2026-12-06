<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Listeners;

use Hypervel\Auth\AuthManager;
use Hypervel\Auth\Events\CurrentDeviceLogout;
use Hypervel\Auth\Events\Login;
use Hypervel\Auth\Events\Logout;
use Hypervel\Auth\Events\OtherDeviceLogout;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClientSessionRepository;

class ManageBrowserSessions
{
    /**
     * Follow authentication evidence and existing browser participation together.
     */
    public function __construct(
        protected AuthManager $auth,
        protected AuthenticationContext $authentication,
        protected BrowserSession $browsers,
        protected ClientSessionRepository $sessions,
    ) {
    }

    /**
     * Follow the actual guard lifecycle without treating cookie recall as fresh authentication.
     */
    public function handle(Login|Logout|CurrentDeviceLogout|OtherDeviceLogout $event): void
    {
        $guard = $this->auth->guard($event->guard);

        if (! $guard instanceof StatefulGuard) {
            return;
        }

        if ($event instanceof Logout || $event instanceof CurrentDeviceLogout) {
            $this->browsers->end($event->guard);
            $this->authentication->forgetAuthentication($event->guard);

            return;
        }

        $provider = $this->auth->getUserProviderName($event->guard);

        if ($provider === null) {
            return;
        }

        if ($event instanceof OtherDeviceLogout) {
            $this->sessions->endOtherBrowsers(
                $provider,
                (string) $event->user->getAuthIdentifier(),
                $event->guard,
                $this->browsers->get($event->guard)['id'] ?? null,
            );

            return;
        }

        if ($guard->viaRemember()) {
            $browser = $this->browsers->get($event->guard);

            if ($browser !== null && ($browser['provider'] !== $provider
                || $browser['user_id'] !== (string) $event->user->getAuthIdentifier())) {
                $this->browsers->end($event->guard);
            }

            return;
        }

        // Explicit login can replace an existing identity without dispatching Logout first.
        $this->browsers->end($event->guard);
        $this->authentication->recordAuthentication($event->guard);
    }
}
