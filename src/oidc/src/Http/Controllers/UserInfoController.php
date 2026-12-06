<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Http\Controllers;

use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Oidc\UserResolver;
use Hypervel\Passport\AccessToken;
use Hypervel\Passport\Bridge\BearerRequestFactory;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Http\AuthenticationChallenge;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use League\OAuth2\Server\Exception\OAuthServerException;

use function in_array;

class UserInfoController
{
    /**
     * Resolve authenticated credentials and their approved identity claims.
     */
    public function __construct(
        protected ServerFactory $servers,
        protected ClientRepository $clients,
        protected UserResolver $users,
        protected ClaimResolver $claims,
        protected AuthenticationChallenge $challenges,
        protected UrlGenerator $urls,
    ) {
    }

    /**
     * Release approved claims for a real OAuth credential and its recorded identity.
     */
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $access = AccessToken::fromPsrRequest($this->servers->validateAuthenticatedRequest($request));

            if (! in_array('openid', $access->oauth_scopes, true)) {
                return new JsonResponse(['error' => 'insufficient_scope'], 403, [
                    'Cache-Control' => 'no-store',
                    'WWW-Authenticate' => $this->challenges->header($request, 'insufficient_scope', ['openid']),
                ]);
            }

            if ($access->oauth_audiences !== [$access->oauth_client_id]
                && ! in_array($this->urls->route('oidc.userinfo'), $access->oauth_audiences, true)) {
                throw new IdentityUnavailableException('The access token does not authorize UserInfo.');
            }

            $token = Passport::tokenModel()::findToken($access->oauth_access_token_id);

            if ($token === null || ($identity = $token->getAttribute('oidc')) === null) {
                throw new IdentityUnavailableException('The access token has no OpenID identity.');
            }

            if ($identity['iss'] !== $this->servers->settings()->issuer || ($identity['client_id'] ?? $identity['aud']) !== (string) $token->client_id) {
                throw new IdentityUnavailableException('The identity credential no longer belongs to this issuer and client.');
            }

            $client = $this->clients->findActive($token->client_id)
                ?? throw new IdentityUnavailableException('The authorizing client is unavailable.');
            $claims = $this->users->withUser($token, fn (OidcAuthenticatable $user): array => [
                'sub' => $identity['sub'],
                ...$this->claims->resolve($user, $token, $client, 'userinfo'),
            ]);

            return new JsonResponse($claims, headers: ['Cache-Control' => 'no-store']);
        } catch (OAuthServerException|IdentityUnavailableException $exception) {
            $error = $exception instanceof OAuthServerException && $exception->getErrorType() === 'invalid_dpop_proof'
                ? 'invalid_dpop_proof' : 'invalid_token';

            // RFC 6750 distinguishes absent or unsupported credentials from an invalid token.
            if (BearerRequestFactory::credentials($request->headers->get('Authorization') ?? '') === null) {
                $error = null;
            }

            return new JsonResponse($error === null ? null : ['error' => $error], 401, [
                'Cache-Control' => 'no-store',
                'WWW-Authenticate' => $this->challenges->header($request, $error),
            ]);
        }
    }
}
