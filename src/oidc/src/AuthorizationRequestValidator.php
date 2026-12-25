<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Passport\Client;
use League\OAuth2\Server\Exception\OAuthServerException;

use function array_any;
use function array_filter;
use function array_key_exists;
use function array_values;
use function explode;
use function filter_var;
use function in_array;
use function is_string;

class AuthorizationRequestValidator
{
    /**
     * Share identity request validation between PAR, browser interaction and approval.
     */
    public function __construct(
        protected ClaimResolver $claims,
        protected IdTokenValidator $tokens,
        protected UrlGenerator $urls,
        protected Registrar $router,
    ) {
    }

    /**
     * Read authoritative Passport parameters, applying the client's identity defaults.
     *
     * @param array<array-key, mixed> $parameters
     * @return array{nonce: null|string, max_age: null|int, acr_values: list<string>, login_hint: null|string, hint_sub: null|string, claims: array<string, array<string, array<string, mixed>>>}
     */
    public function validate(array $parameters, Client $client): array
    {
        if (array_key_exists('request', $parameters)) {
            throw new OAuthServerException('Signed request objects are not supported.', 3, 'request_not_supported', 400);
        }

        // OIDC requires an explicit callback even when OAuth can infer the client's only URI.
        if ($this->parameter($parameters, 'redirect_uri') === null) {
            throw OAuthServerException::invalidRequest('redirect_uri');
        }

        $claims = $this->claims->parse($this->parameter($parameters, 'claims'));

        if (! empty($claims['userinfo']) && isset($parameters['resource'])
            && (! $this->router->has('oidc.userinfo')
                || ! in_array($this->urls->route('oidc.userinfo'), (array) $parameters['resource'], true))) {
            throw new OAuthServerException('Requested UserInfo claims require authorization for the UserInfo resource.', 0, 'invalid_target', 400);
        }

        $maxAge = $client->getAttribute('default_max_age');

        if (array_key_exists('max_age', $parameters)) {
            $maxAge = filter_var($this->parameter($parameters, 'max_age'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

            if ($maxAge === false) {
                throw OAuthServerException::invalidRequest('max_age');
            }
        }

        $acrValues = $client->getAttribute('default_acr_values') ?? [];

        $requestedAcr = $this->claims->requestedValues($claims['id_token']['acr'] ?? []);

        if ($requestedAcr !== null) {
            $acrValues = $requestedAcr;
        } elseif (($requestedAcrValues = $this->parameter($parameters, 'acr_values')) !== null) {
            $acrValues = array_values(array_filter(explode(' ', $requestedAcrValues), static fn (string $value): bool => $value !== ''));
        }

        if (array_any($acrValues, static fn (mixed $value): bool => ! is_string($value) || $value === '')) {
            throw OAuthServerException::invalidRequest('claims', 'Requested authentication context classes must be nonempty strings.');
        }

        $hint = $this->parameter($parameters, 'id_token_hint');

        return [
            'nonce' => $this->parameter($parameters, 'nonce'),
            'max_age' => $maxAge,
            'acr_values' => $acrValues,
            'login_hint' => $this->parameter($parameters, 'login_hint'),
            'hint_sub' => $hint === null ? null : $this->tokens->validateHint($hint, $parameters['client_id'] ?? (string) $client->getKey())->claims()->get('sub'),
            'claims' => $claims,
        ];
    }

    /**
     * Preserve protocol strings exactly, including nonce and login-hint whitespace.
     *
     * @param array<array-key, mixed> $parameters
     */
    protected function parameter(array $parameters, string $name): ?string
    {
        if (! array_key_exists($name, $parameters)) {
            return null;
        }

        if (! is_string($parameters[$name])) {
            throw OAuthServerException::invalidRequest($name);
        }

        return $parameters[$name];
    }
}
