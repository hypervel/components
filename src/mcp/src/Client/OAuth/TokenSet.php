<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Client\OAuth;

use Hypervel\Mcp\Client\OAuth\Enums\TokenEndpointAuthMethod;
use SensitiveParameter;

use function time;

class TokenSet
{
    /**
     * Create a token set and its associated client credentials.
     */
    public function __construct(
        #[SensitiveParameter]
        public string $accessToken,
        #[SensitiveParameter]
        public ?string $refreshToken = null,
        public ?int $expiresAt = null,
        public string $tokenType = 'Bearer',
        public ?string $scope = null,
        public ?string $clientId = null,
        #[SensitiveParameter]
        public ?string $clientSecret = null,
        public ?TokenEndpointAuthMethod $tokenEndpointAuthMethod = null,
    ) {
    }

    /**
     * Create a token set from an authorization server response.
     *
     * @param array<string, mixed> $data
     */
    public static function fromResponse(array $data): self
    {
        $expiresIn = isset($data['expires_in']) ? (int) $data['expires_in'] : null;

        return new self(
            accessToken: (string) ($data['access_token'] ?? ''),
            refreshToken: isset($data['refresh_token']) ? (string) $data['refresh_token'] : null,
            expiresAt: $expiresIn !== null ? time() + $expiresIn : null,
            tokenType: (string) ($data['token_type'] ?? 'Bearer'),
            scope: isset($data['scope']) ? (string) $data['scope'] : null,
        );
    }
}
