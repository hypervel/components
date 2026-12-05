<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Integrations\Passport\Http\Controllers;

use Hypervel\Passport\Bridge\AccessTokenRepository;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientAuthenticator;
use Hypervel\Passport\Http\Controllers\TokenManagementController as BaseController;
use Hypervel\Passport\Http\Responses\AuthorizationResponse;
use Hypervel\Passport\RefreshToken;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\Token;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;

class TokenManagementController extends BaseController
{
    /**
     * Create the tenant-aware token management controller.
     */
    public function __construct(
        ClientAuthenticator $authenticator,
        AccessTokenRepository $tokens,
        ServerFactory $servers,
        AuthorizationResponse $responses,
        protected PassportIntegration $integration,
    ) {
        parent::__construct($authenticator, $tokens, $servers, $responses);
    }

    /**
     * Limit introspection to credentials whose owner the inspecting client may access.
     *
     * @param array<string, mixed> $claims
     * @return array<string, mixed>
     */
    protected function metadata(Client $client, Token|RefreshToken $token, array $claims): array
    {
        $metadata = parent::metadata($client, $token, $claims);

        // Access authentication checks the issuing client; refresh and cross-client
        // introspection must also check the client asking about this credential.
        if ($metadata['active'] && ($token instanceof RefreshToken || $client->getKey() !== $token->client_id)
            && ! $this->integration->allowsCredentialTenant($token->getAttribute('tenant_id'), $client)) {
            return ['active' => false];
        }

        return $metadata;
    }
}
