<?php

declare(strict_types=1);

namespace Hypervel\Passport\Bridge;

use Hypervel\Passport\ClientRepository as ClientModelRepository;
use Hypervel\Passport\Exceptions\ClientAuthorizationException;
use Hypervel\Passport\Passport;
use Hypervel\Support\Arr;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RedirectUriValidators\RedirectUriValidator;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    use PersistsTokens;

    /**
     * Create a new authorization code entity.
     *
     * {@inheritdoc}
     */
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCode;
    }

    /**
     * Persist a new authorization code.
     *
     * {@inheritdoc}
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $issuance = TokenIssuance::current();

        $client = $authCodeEntity->getClient();
        $clients = app(ClientModelRepository::class);
        $identifier = $client->getIdentifier();
        if ($clients->isStatelessIdentifier($identifier) || $clients->isResolvableIdentifier($identifier)) {
            $redirectUri = $authCodeEntity->getRedirectUri() ?? Arr::first(Arr::wrap($client->getRedirectUri()));
            $record = $clients->findActive($identifier)
                ?? throw ClientAuthorizationException::accessDenied('The client could not be resolved.');
            $this->ensureRedirectUriIsRegistered($record->redirect_uris, $redirectUri);

            $client = app(ClientRepository::class)->persistClientEntity($client);
            $this->ensureRedirectUriIsRegistered($client->getRedirectUri(), $redirectUri);
            $authCodeEntity->setClient($client);
        }

        $code = Passport::authCode()->forceFill([
            ...($issuance?->attributes() ?? []),
            'id' => $authCodeEntity->getIdentifier(),
            'user_id' => $authCodeEntity->getUserIdentifier(),
            'client_id' => $authCodeEntity->getClient()->getIdentifier(),
            'scopes' => $authCodeEntity->getScopes(),
            'resources' => $issuance?->resources,
            'dpop_jkt' => $issuance?->dpopJkt,
            'revoked' => false,
            'expires_at' => $authCodeEntity->getExpiryDateTime(),
        ]);

        $this->saveToken($code);
    }

    /**
     * Ensure the given redirect URI is registered for the client.
     *
     * @param string|string[] $redirectUris
     */
    protected function ensureRedirectUriIsRegistered(array|string $redirectUris, ?string $redirectUri): void
    {
        if ($redirectUri === null || ! (new RedirectUriValidator($redirectUris))->validateRedirectUri($redirectUri)) {
            throw ClientAuthorizationException::accessDenied('The redirect URI is no longer registered for the client.');
        }
    }

    /**
     * Revoke an authorization code.
     *
     * {@inheritdoc}
     */
    public function revokeAuthCode(string $codeId): void
    {
        Passport::authCode()->newQuery()->whereKey($codeId)->update(['revoked' => true]);
    }

    /**
     * Determine whether an authorization code has been revoked.
     *
     * {@inheritdoc}
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        $code = Passport::authCode();
        TokenIssuance::ensureRedemptionAllowed($code->getConnection());

        $record = $code->newQuery()->useWritePdo()->find($codeId);
        $issuance = TokenIssuance::current();
        $issuance?->setGrant($record);

        if ($record === null) {
            return true;
        }

        if ($record->dpop_jkt !== null && $record->dpop_jkt !== $issuance?->dpopJkt) {
            throw OAuthServerException::invalidGrant();
        }

        if ($record->revoked) {
            TokenIssuance::revokeAuthCodeTokens($record);

            return true;
        }

        return false;
    }
}
