<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk;

use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Http\Auth\HeaderAuthenticator;
use Hypervel\Saloon\Http\Auth\MultiAuthenticator;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use SensitiveParameter;

class Authentication
{
    /**
     * Create the authenticator.
     */
    public static function apiKey(
        #[SensitiveParameter]
        string $token,
    ): HeaderAuthenticator {
        return new HeaderAuthenticator($token, 'X-Api-Key');
    }

    /**
     * Create the authenticator.
     */
    public static function provider(
        #[SensitiveParameter]
        string $token,
    ): TokenAuthenticator {
        return new TokenAuthenticator($token);
    }

    /**
     * Combine all authenticators required by this security alternative.
     *
     * @param Authenticator $apiKey Authentication for apiKey.
     * @param Authenticator $provider Authentication for provider.
     */
    public static function apiKeyAndProvider(
        #[SensitiveParameter]
        Authenticator $apiKey,
        #[SensitiveParameter]
        Authenticator $provider,
    ): MultiAuthenticator {
        return new MultiAuthenticator($apiKey, $provider);
    }
}
