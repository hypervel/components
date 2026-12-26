<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Passport\Client;
use Hypervel\Passport\ServerFactory;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;

class AuthorizationIdentity
{
    /**
     * Bind identity capture to the server, subject policy and actual authentication evidence.
     */
    public function __construct(
        protected ServerFactory $servers,
        protected SubjectGenerator $subjects,
        protected AuthenticationContext $authentication,
        protected ClaimResolver $claims,
    ) {
    }

    /**
     * Capture identity without reading profile claims or treating a hint as authentication.
     *
     * @param array{aud?: null|string, nonce: null|string, max_age: null|int, acr_values: list<string>, login_hint: null|string, hint_sub: null|string, claims: array<string, array<string, array<string, mixed>>>} $request
     * @return array<string, mixed>
     *
     * @phpstan-assert !null $provider
     */
    public function capture(Authenticatable $user, ?string $provider, string $guard, Client $client, array $request): array
    {
        if (! $user instanceof OidcAuthenticatable || $provider === null) {
            throw new LogicException('OpenID Connect requires an OidcAuthenticatable user and an explicit approving provider.');
        }

        $issuer = $this->servers->settings()->issuer
            ?? throw new LogicException('OpenID Connect requires an authorization server issuer.');
        $subject = $this->subjects->generate($user, $provider, $client, $issuer);

        if (($request['hint_sub'] !== null && $request['hint_sub'] !== $subject)
            || ! $this->claims->matches($subject, $request['claims']['id_token']['sub'] ?? [])) {
            throw OAuthServerException::accessDenied('The authenticated user does not match the requested identity.');
        }

        $evidence = $this->authentication->evidence($guard);
        $time = $evidence['auth_time'] ?? null;
        $timeOptions = $request['claims']['id_token']['auth_time'] ?? [];
        $requiresTime = $request['max_age'] !== null || $client->getAttribute('require_auth_time') || ($timeOptions['essential'] ?? false);
        $this->validateAssurance($evidence, $request['claims'], $requiresTime);

        // Required auth_time reports the actual timestamp; only optional inclusion follows the value filter.
        if (! $requiresTime && ! $this->claims->matches($time, $timeOptions)) {
            $time = null;
        }

        $methods = $evidence['amr'] ?? [];

        return [
            'iss' => $issuer,
            'sub' => $subject,
            'aud' => $request['aud'] ?? (string) $client->getKey(),
            ...($client->getKey() !== null && isset($request['aud']) && $request['aud'] !== $client->getKey()
                ? ['client_id' => (string) $client->getKey()]
                : []),
            'auth_time' => $time,
            'acr' => $evidence['acr'] ?? null,
            'amr' => $this->claims->matches($methods, $request['claims']['id_token']['amr'] ?? []) ? $methods : [],
            'nonce' => $request['nonce'],
            'claims' => $request['claims'],
        ];
    }

    /**
     * Recheck essential assurance without expiring a challenge while the user reads consent.
     *
     * @param null|array{auth_time: int, acr: null|string, amr: list<string>} $evidence
     * @param array<string, array<string, array<string, mixed>>> $claims
     */
    public function validateAssurance(?array $evidence, array $claims, bool $requiresTime): void
    {
        $acr = $claims['id_token']['acr'] ?? [];

        if ($requiresTime && $evidence === null) {
            throw OAuthServerException::accessDenied('The requested authentication time is unavailable.');
        }

        if (($acr['essential'] ?? false)
            && (($evidence['acr'] ?? null) === null || ! $this->claims->matches($evidence['acr'], $acr))) {
            throw OAuthServerException::accessDenied('The authentication does not satisfy the required assurance.');
        }
    }
}
