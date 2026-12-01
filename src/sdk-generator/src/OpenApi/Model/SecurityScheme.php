<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class SecurityScheme
{
    /**
     * Describe a named authentication scheme and its resolved declaration.
     *
     * @param 'apiKey'|'http'|'mutualTLS'|'oauth2'|'openIdConnect' $type
     * @param null|'cookie'|'header'|'query' $location
     * @param array<string, OAuthFlow> $flows
     */
    public function __construct(
        public string $name,
        public string $type,
        public ?string $description,
        public ?string $parameter,
        public ?string $location,
        public ?string $httpScheme,
        public ?string $bearerFormat,
        public array $flows,
        public ?string $openIdConnectUrl,
        public SourceTarget $rawSource,
        public SourceTarget $declaration,
    ) {
    }
}
