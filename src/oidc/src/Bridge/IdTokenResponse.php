<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Bridge;

use Hypervel\Oidc\ClientSessionRepository;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\IdTokenFactory;
use Hypervel\Oidc\UserResolver;
use Hypervel\Passport\AuthCode;
use Hypervel\Passport\Bridge\BearerTokenResponse;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\RefreshToken;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use SensitiveParameter;

use function in_array;

class IdTokenResponse extends BearerTokenResponse
{
    /**
     * Add identity tokens using the same credential issuance and user-resolution boundaries.
     */
    public function __construct(
        protected UserResolver $users,
        protected ClientRepository $clients,
        protected ClientSessionRepository $sessions,
        protected IdTokenFactory $tokens,
    ) {
    }

    /**
     * Produce the ID token inside issuance, preserving Passport's scope and token-type response.
     */
    protected function getExtraParams(#[SensitiveParameter] AccessTokenEntityInterface $accessToken): array
    {
        $parameters = parent::getExtraParams($accessToken);
        $token = $this->getToken();

        if ($token === null || $token->getAttribute('oidc') === null || ! in_array('openid', $token->scopes ?? [], true)) {
            return $parameters;
        }

        try {
            $client = $this->clients->findActive($token->client_id)
                ?? throw new IdentityUnavailableException('The authorizing client is no longer available.');
            $parameters['id_token'] = $this->users->withUser($token, function (OidcAuthenticatable $user) use ($token, $client, $accessToken): string {
                if ($this->getGrant() instanceof AuthCode) {
                    $this->sessions->ensureActive($token);
                }

                return $this->tokens->make($token, $user, $client, $accessToken->toString(), $this->getGrant() instanceof RefreshToken);
            });
        } catch (IdentityUnavailableException $exception) {
            throw OAuthServerException::invalidGrant($exception->getMessage());
        }

        return $parameters;
    }
}
