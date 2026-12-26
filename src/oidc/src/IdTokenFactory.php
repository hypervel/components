<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use DateInterval;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\Exceptions\IdentityUnavailableException;
use Hypervel\Passport\Bridge\RsaSigner;
use Hypervel\Passport\Client;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\Token;
use Hypervel\Support\Facades\Date;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Builder;
use SensitiveParameter;

use function base64_encode;
use function hash;
use function max;
use function rtrim;
use function strtr;
use function substr;

class IdTokenFactory
{
    /**
     * Create identity tokens using the authorization server's retained signing keys.
     */
    public function __construct(
        protected ServerFactory $servers,
        protected OidcSettingsResolver $settings,
        protected ClaimResolver $claims,
    ) {
    }

    /**
     * Sign the saved identity and currently authorized profile claims.
     */
    public function make(Token $token, OidcAuthenticatable $user, Client $client, #[SensitiveParameter] string $accessToken, bool $refresh = false): string
    {
        $context = $token->getAttribute('oidc');

        $issuer = $this->servers->settings()->issuer;

        if ($issuer === null || $context['iss'] !== $issuer || ($context['client_id'] ?? $context['aud']) !== (string) $client->getKey()) {
            throw new IdentityUnavailableException('The identity credential no longer belongs to this issuer and client.');
        }

        $now = Date::now()->toImmutable();
        $lifetime = $this->settings->resolve()->idTokenLifetime;
        // Expired ID tokens remain logout hints until their original browser session ends,
        // even after configuration shortens new sessions. Refresh never extends that deadline.
        $retention = max($lifetime, ($context['sid_expires_at'] ?? 0) - $now->unix());
        $key = $this->servers->signingKey(new DateInterval('PT' . $retention . 'S'));
        $builder = Builder::new(new JoseEncoder, ChainedFormatter::withUnixTimestampDates())
            ->withHeader('kid', $key->getKeyId())
            ->issuedBy($issuer)
            ->relatedTo($context['sub'])
            ->permittedFor($context['aud'])
            ->issuedAt($now)
            ->expiresAt($now->addSeconds($lifetime));

        if (isset($context['client_id'])) {
            $builder = $builder->withClaim('passport_client_id', $context['client_id']);
        }

        foreach (['auth_time', 'acr', 'sid'] as $name) {
            if (isset($context[$name])) {
                $builder = $builder->withClaim($name, $context[$name]);
            }
        }

        if (! empty($context['amr'])) {
            $builder = $builder->withClaim('amr', $context['amr']);
        }

        if (! $refresh && isset($context['nonce'])) {
            $builder = $builder->withClaim('nonce', $context['nonce']);
        }

        // RS256 uses the left half of SHA-256 over the exact access token returned to the client.
        $builder = $builder->withClaim('at_hash', rtrim(strtr(base64_encode(substr(hash('sha256', $accessToken, true), 0, 16)), '+/', '-_'), '='));

        foreach ($this->claims->resolve($user, $token, $client, 'id_token') as $name => $value) {
            // @phpstan-ignore argument.type (a resolved claim has a name)
            $builder = $builder->withClaim((string) $name, $value);
        }

        return $builder->getToken(new RsaSigner, $key->getParsedKey())->toString();
    }
}
