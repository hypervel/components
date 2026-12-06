<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Contracts;

use Hypervel\Passport\Contracts\OAuthenticatable;
use Hypervel\Passport\Token;

interface OidcAuthenticatable extends OAuthenticatable
{
    /**
     * Return a stable public subject for the approving provider.
     */
    public function getOidcSubject(string $provider): string;

    /**
     * Return profile claims available for the given credential.
     *
     * @return array<string, mixed>
     */
    public function getOidcClaims(Token $token): array;
}
