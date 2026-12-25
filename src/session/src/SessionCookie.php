<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Request;
use Hypervel\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * @internal
 */
final class SessionCookie
{
    /**
     * Apply the request's session scope to a credential cookie, including when expiring it.
     *
     * @param null|''|'lax'|'none'|'strict' $sameSite
     */
    public static function scope(
        Cookie $cookie,
        ?Request $request,
        ?Repository $config,
        ?string $sameSite = null,
        bool $requireSecure = false,
    ): Cookie {
        if ($request === null || $config === null) {
            return $cookie;
        }

        $settings = StartSession::resolveCookieConfig($request, $config->array('session'));

        // Passing a host-only domain back through the jar would restore its default domain.
        return new Cookie(
            $cookie->getName(),
            $cookie->getValue(),
            $cookie->getExpiresTime(),
            $settings['path'],
            $settings['domain'],
            $requireSecure ? true : $settings['secure'],
            true,
            $cookie->isRaw(),
            $sameSite ?? $settings['same_site'],
            $settings['partitioned'],
        );
    }
}
