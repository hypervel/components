<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Lcobucci\JWT\UnencryptedToken;
use League\OAuth2\Server\Exception\OAuthServerException;

use function in_array;

class LogoutRequestValidator
{
    public const array PARAMETERS = ['id_token_hint', 'client_id', 'post_logout_redirect_uri', 'state', 'logout_hint', 'ui_locales'];

    /**
     * Resolve registered relying parties and validate their logout hints.
     */
    public function __construct(protected IdTokenValidator $tokens, protected ClientRepository $clients)
    {
    }

    /**
     * Validate client identity before permitting any post-logout redirect.
     *
     * @param array<string, string> $parameters
     * @return array{client: null|Client, hint: null|UnencryptedToken, redirect_uri: null|string}
     */
    public function validate(array $parameters): array
    {
        $clientId = $parameters['client_id'] ?? null;
        $hint = isset($parameters['id_token_hint']) ? $this->tokens->validateHint($parameters['id_token_hint'], $clientId) : null;
        $clientId ??= $hint?->claims()->get('aud')[0] ?? null;
        // Ending existing participation must remain possible after client revocation or membership removal.
        $client = $clientId === null ? null : $this->clients->find($clientId);
        // A public identifier can later resolve to a different registration from the one that received the hint.
        if ($hint !== null && $client?->getKey() !== $hint->claims()->get('passport_client_id', $clientId)) {
            $client = null;
        }

        if ($clientId !== null && $client === null && $hint === null) {
            throw OAuthServerException::invalidRequest('client_id');
        }

        $redirect = $parameters['post_logout_redirect_uri'] ?? null;

        if ($redirect !== null && ($client === null || ! in_array($redirect, $client->getAttribute('post_logout_redirect_uris') ?? [], true))) {
            throw OAuthServerException::invalidRequest('post_logout_redirect_uri');
        }

        return ['client' => $client, 'hint' => $hint, 'redirect_uri' => $redirect];
    }
}
