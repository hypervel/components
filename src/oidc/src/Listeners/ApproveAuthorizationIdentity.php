<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Listeners;

use Hypervel\Oidc\AuthenticationContext;
use Hypervel\Oidc\AuthorizationIdentity;
use Hypervel\Oidc\BrowserSession;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Passport\Enums\AuthorizationApproval;
use Hypervel\Passport\Events\AuthorizationApproved;
use League\OAuth2\Server\Exception\OAuthServerException;

use function array_intersect;
use function array_values;
use function in_array;

class ApproveAuthorizationIdentity
{
    /**
     * Finalize identity permissions and browser participation inside authorization issuance.
     */
    public function __construct(
        protected AuthorizationIdentity $identities,
        protected ClaimResolver $claims,
        protected AuthenticationContext $authentication,
        protected BrowserSession $browsers,
        protected ClientSessionRepository $sessions,
    ) {
    }

    /**
     * Bind final consent to the same identity and current claim policy before creating credentials.
     */
    public function handle(AuthorizationApproved $event): void
    {
        if (! in_array('openid', $event->scopes, true)) {
            // Device authorization can have saved the audience before the user chose the scopes.
            $event->attributes['oidc'] = null;
            $this->authentication->forgetRequestedAuthentication();

            return;
        }

        $saved = $event->attributes['oidc'] ?? throw OAuthServerException::accessDenied('No OpenID identity was presented for approval.');
        $maxAge = $event->grantType === 'authorization_code'
            ? ($event->parameters['max_age'] ?? $event->client->getAttribute('default_max_age'))
            : null;
        $identity = $this->identities->capture($event->user, $event->provider, $event->guard, $event->client, [
            'aud' => $saved['aud'],
            'nonce' => $saved['nonce'],
            'max_age' => $maxAge === null ? null : (int) $maxAge,
            'acr_values' => [],
            'login_hint' => null,
            'hint_sub' => $saved['sub'],
            'claims' => $saved['claims'],
        ]);

        if ($identity['iss'] !== $saved['iss']) {
            throw OAuthServerException::accessDenied('The authorization server changed during approval.');
        }

        $available = $this->claims->permissions($this->claims->requested($event->scopes, $saved['claims'], $event->client));
        $identity['approved_claims'] = array_values(array_intersect($event->permissions['oidc.claims'] ?? [], $available));
        $identity['offline_access'] = in_array('offline_access', $event->scopes, true)
            && $event->client->hasGrantType('refresh_token')
            && $event->approval !== AuthorizationApproval::Remembered;

        if ($event->grantType === 'authorization_code') {
            $browser = $this->browsers->forUser($event->guard, $event->provider, (string) $event->user->getAuthIdentifier());
            $identity['sid'] = $this->browsers->sessionId($browser['id'], $identity['iss'], $identity['aud']);
            $identity['sid_expires_at'] = $browser['expires_at'];
            $identity['client_session_id'] = $this->sessions->record($browser, $event->guard, $event->client, $identity)->getKey();
        }

        $event->attributes['oidc'] = $identity;
        $this->authentication->forgetRequestedAuthentication();
    }
}
