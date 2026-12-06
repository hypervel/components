<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Listeners;

use Hypervel\Oidc\AuthorizationIdentity;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Passport\Bridge\DeviceCode;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Scope;
use League\OAuth2\Server\Entities\DeviceCodeEntityInterface;

use function array_map;
use function in_array;

class CaptureAuthorizationIdentity
{
    /**
     * Capture the approved principal and available claim permissions.
     */
    public function __construct(
        protected AuthorizationIdentity $identities,
        protected ClaimResolver $claims,
    ) {
    }

    /**
     * Present claim permissions alongside Passport's scopes, preserving other integrations.
     */
    public function handle(AuthorizationUserResolved $event): void
    {
        $scopes = array_map(static fn (Scope $scope): string => $scope->id, $event->scopes);

        if (! in_array('openid', $scopes, true)) {
            return;
        }

        // Device approval browser fields are not the device client's authorization parameters.
        if ($event->authorizationRequest instanceof DeviceCodeEntityInterface) {
            $request = ['nonce' => null, 'max_age' => null, 'acr_values' => [], 'login_hint' => null, 'hint_sub' => null, 'claims' => []];
            if ($event->authorizationRequest instanceof DeviceCode) {
                $request['aud'] = $event->authorizationRequest->model?->getAttribute('oidc')['aud'] ?? null;
            }
        } else {
            $request = $event->request->attributes->get('oidc.authorization');
            $request['aud'] = $event->parameters['client_id'] ?? null;
        }

        $event->attributes['oidc'] = $this->identities->capture($event->user, $event->provider, $event->guard, $event->client, $request);
        $event->permissions['oidc.claims'] = $this->claims->permissions($this->claims->requested($scopes, $request['claims'], $event->client));
    }
}
