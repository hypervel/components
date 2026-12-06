<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Concerns;

use Hypervel\Contracts\Auth\MustVerifyEmail;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Passport\Token;

use function array_key_exists;
use function base64_encode;
use function hash;
use function rtrim;
use function strtr;

/**
 * @mixin Model
 * @mixin OidcAuthenticatable
 */
trait HasOidcIdentity
{
    /**
     * Return a provider-qualified public subject independent of signing keys.
     */
    public function getOidcSubject(string $provider): string
    {
        return rtrim(strtr(base64_encode(hash(
            'sha256',
            "oidc-subject\0" . $provider . "\0" . $this->getAuthIdentifier(),
            true,
        )), '+/', '-_'), '=');
    }

    /**
     * Return common profile attributes without loading relationships.
     *
     * @return array<string, mixed>
     */
    public function getOidcClaims(Token $token): array
    {
        $claims = [];

        foreach (['name', 'email'] as $name) {
            if (array_key_exists($name, $this->getAttributes()) && ($value = $this->getAttribute($name)) !== null) {
                $claims[$name] = $value;
            }
        }

        if (isset($claims['email']) && $this instanceof MustVerifyEmail) {
            $claims['email_verified'] = $this->hasVerifiedEmail();
        }

        return $claims;
    }
}
