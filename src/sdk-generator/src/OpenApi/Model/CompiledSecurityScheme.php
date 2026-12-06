<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Http\Auth\BasicAuthenticator;
use Hypervel\Saloon\Http\Auth\CertificateAuthenticator;
use Hypervel\Saloon\Http\Auth\CookieAuthenticator;
use Hypervel\Saloon\Http\Auth\DigestAuthenticator;
use Hypervel\Saloon\Http\Auth\HeaderAuthenticator;
use Hypervel\Saloon\Http\Auth\QueryAuthenticator;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use Hypervel\SdkGenerator\Definition\OAuthFlow as SelectedOAuthFlow;

readonly class CompiledSecurityScheme
{
    /** @var null|class-string<Authenticator> */
    public ?string $authenticator;

    /**
     * Retain helper policies separately from the provider's security declaration.
     *
     * @param list<SelectedOAuthFlow> $flows
     */
    public function __construct(
        public SecurityScheme $source,
        public ?string $name,
        public array $flows,
        public bool $basicClientCredentials,
    ) {
        if ($source->type === 'apiKey') {
            /** @var 'cookie'|'header'|'query' $location */
            $location = $source->location;
            $this->authenticator = match ($location) {
                'header' => HeaderAuthenticator::class,
                'query' => QueryAuthenticator::class,
                'cookie' => CookieAuthenticator::class,
            };

            return;
        }

        $this->authenticator = match ($source->type) {
            'http' => match ($source->httpScheme) {
                'basic' => BasicAuthenticator::class,
                'bearer' => TokenAuthenticator::class,
                'digest' => DigestAuthenticator::class,
                default => null,
            },
            'oauth2', 'openIdConnect' => TokenAuthenticator::class,
            'mutualTLS' => CertificateAuthenticator::class,
        };
    }
}
