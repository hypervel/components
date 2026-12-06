<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class OAuthFlow
{
    /**
     * Retain declared OAuth endpoints and available scopes without credentials.
     *
     * @param 'authorizationCode'|'clientCredentials'|'implicit'|'password' $name
     * @param array<array-key, string> $scopes
     */
    public function __construct(
        public string $name,
        public ?string $authorizationUrl,
        public ?string $tokenUrl,
        public ?string $refreshUrl,
        public array $scopes,
        public SourceTarget $rawSource,
    ) {
    }
}
