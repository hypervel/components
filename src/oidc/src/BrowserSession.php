<?php

declare(strict_types=1);

namespace Hypervel\Oidc;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Cookie\QueueingFactory;
use Hypervel\Session\SessionCookie;
use Hypervel\Support\Facades\Date;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Cookie;

use function base64_encode;
use function bin2hex;
use function hash;
use function hash_hmac;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;
use function rtrim;
use function strtr;

class BrowserSession
{
    /**
     * Manage encrypted browser continuity and its recorded participation.
     */
    public function __construct(
        protected QueueingFactory $cookies,
        protected Repository $config,
        protected ClientSessionRepository $sessions,
    ) {
    }

    /**
     * Reuse continuity only for the actual approving principal and its fixed lifetime.
     *
     * @return array{id: string, provider: string, user_id: string, expires_at: int}
     */
    public function forUser(string $guard, string $provider, string $userId): array
    {
        $session = $this->get($guard);

        if ($session !== null && $session['provider'] === $provider && $session['user_id'] === $userId
            && $session['expires_at'] > Date::now()->unix()) {
            return $session;
        }

        $this->end($guard);

        return $this->create($guard, $provider, $userId);
    }

    /**
     * End browser participation even when the application's authentication session has expired.
     */
    public function end(string $guard): void
    {
        if (($session = $this->get($guard)) === null) {
            return;
        }

        $this->sessions->endBrowser($session['id'], $guard);
        $this->forget($guard);
    }

    /**
     * Read browser continuity, including expired records needed to end RP participation.
     *
     * The web group's EncryptCookies middleware authenticates this value. It is not login evidence.
     *
     * @return null|array{id: string, provider: string, user_id: string, expires_at: int}
     */
    public function get(string $guard): ?array
    {
        $name = $this->cookieName($guard);
        $queued = $this->cookies->queued($name);
        $value = $queued === null ? $this->cookies->getDecrypted($name) : $queued->getValue();

        if ($value === null || $value === '') {
            return null;
        }

        $session = json_decode($value, true, 8);

        return is_array($session) && is_string($session['id'] ?? null) && is_string($session['provider'] ?? null)
            && is_string($session['user_id'] ?? null) && is_int($session['expires_at'] ?? null) ? $session : null;
    }

    /**
     * Start a fixed-lifetime browser identity after ending any previous participation.
     *
     * @return array{id: string, provider: string, user_id: string, expires_at: int}
     */
    protected function create(string $guard, string $provider, string $userId): array
    {
        $lifetime = $this->config->integer('oidc.session_lifetime');

        if ($lifetime <= 0) {
            throw new InvalidArgumentException('The OIDC browser session lifetime must be positive.');
        }

        $session = [
            'id' => bin2hex(random_bytes(32)),
            'provider' => $provider,
            'user_id' => $userId,
            'expires_at' => Date::now()->unix() + $lifetime,
        ];
        $cookie = $this->cookies->make(
            $this->cookieName($guard),
            json_encode($session, JSON_THROW_ON_ERROR),
            secure: $this->config->nullableBoolean('session.secure') === true || $this->config->string('app.env') === 'production',
            httpOnly: true,
            sameSite: 'lax',
        )->withExpires($session['expires_at']);
        $this->queueCookie($cookie);

        return $session;
    }

    /**
     * Remove continuity from this response and subsequent reads within the request.
     */
    protected function forget(string $guard): void
    {
        $this->queueCookie($this->cookies->forget($this->cookieName($guard)));
    }

    /**
     * Follow the login cookie's scope while retaining the OIDC cookie policy.
     */
    private function queueCookie(Cookie $cookie): void
    {
        $request = RequestContext::getOrNull();

        $this->cookies->queue(SessionCookie::scope(
            $cookie,
            $request,
            $this->config,
            sameSite: 'lax',
            requireSecure: $request !== null && $this->config->string('app.env') === 'production',
        ));
    }

    /**
     * Derive a separate identifier for each issuer and relying party without growing the browser cookie.
     */
    public function sessionId(string $browserId, string $issuer, string $clientId): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', json_encode([$issuer, $clientId], JSON_THROW_ON_ERROR), $browserId, true)), '+/', '-_'), '=');
    }

    /**
     * Name the guard's cookie independently of the PHP session identifier.
     */
    public function cookieName(string $guard): string
    {
        return 'oidc_session_' . hash('xxh128', $guard);
    }
}
