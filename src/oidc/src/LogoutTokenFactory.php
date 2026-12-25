<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use DateInterval;
use Hypervel\Passport\Bridge\RsaSigner;
use Hypervel\Passport\ServerFactory;
use Hypervel\Support\Facades\Date;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Builder;
use LogicException;

use function bin2hex;
use function random_bytes;

class LogoutTokenFactory
{
    /**
     * Sign notifications using the current authorization server's keys.
     */
    public function __construct(protected ServerFactory $servers)
    {
    }

    /**
     * Sign a fresh logout notification in the session's original server context.
     */
    public function make(string $issuer, string $clientId, string $subject, string $sessionId): string
    {
        if ($this->servers->settings()->issuer !== $issuer) {
            throw new LogicException('The logout session issuer does not match the current authorization server.');
        }

        $lifetime = new DateInterval('PT120S');
        $key = $this->servers->signingKey($lifetime);
        $now = Date::now()->toImmutable();

        return Builder::new(new JoseEncoder, ChainedFormatter::withUnixTimestampDates())
            ->withHeader('typ', 'logout+jwt')
            ->withHeader('kid', $key->getKeyId())
            ->issuedBy($issuer)
            // @phpstan-ignore argument.type (a logout session stores its client and subject)
            ->permittedFor($clientId)
            // @phpstan-ignore argument.type (a logout session stores its client and subject)
            ->relatedTo($subject)
            ->identifiedBy(bin2hex(random_bytes(16)))
            ->issuedAt($now)
            ->expiresAt($now->add($lifetime))
            ->withClaim('sid', $sessionId)
            ->withClaim('events', ['http://schemas.openid.net/event/backchannel-logout' => (object) []])
            ->getToken(new RsaSigner, $key->getParsedKey())
            ->toString();
    }
}
