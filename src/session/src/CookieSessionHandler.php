<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Cookie\QueueingFactory as CookieJar;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Http\Request;
use Hypervel\Support\InteractsWithTime;
use LogicException;
use RuntimeException;
use SessionHandlerInterface;
use Symfony\Component\HttpFoundation\Cookie;

use function is_array;
use function is_int;
use function is_string;
use function serialize;
use function session_create_id;
use function spl_object_id;
use function unserialize;

class CookieSessionHandler implements SessionHandlerInterface
{
    use InteractsWithTime;

    /**
     * Context key prefix for the current request.
     */
    protected const string REQUEST_CONTEXT_KEY_PREFIX = '__session.cookie.request.';

    /**
     * Create a new cookie driven handler instance.
     *
     * @param CookieJar $cookie the cookie jar instance
     * @param int $minutes the number of minutes the session should be valid
     * @param bool $expireOnClose indicates whether the session should be expired when the browser closes
     * @param null|Repository $config the session settings for request cookies
     */
    public function __construct(
        protected CookieJar $cookie,
        protected int $minutes,
        protected bool $expireOnClose = false,
        protected ?Repository $config = null,
    ) {
    }

    public function open(string $savePath, string $sessionName): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    /**
     * Create a new session ID.
     */
    public function create_sid(): string
    {
        return session_create_id() ?: throw new RuntimeException('Unable to create a session ID.');
    }

    /**
     * Determine if the session ID exists.
     */
    public function validateId(string $id): bool
    {
        return $this->getRequest()->cookies->has($id);
    }

    public function read(string $sessionId): false|string
    {
        // The session is stored in a cookie named after its ID, which no list can name.
        // Left unencrypted, the client could write its own session, login included.
        if (EncryptCookies::encryptsOnlyListedCookies()) {
            throw new LogicException(
                'The cookie session driver cannot be used when only listed cookies are encrypted. '
                . 'Encrypt every cookie or use another session driver.'
            );
        }

        $value = $this->getRequest()->cookies->get($sessionId) ?: '';
        $decoded = @unserialize($value, ['allowed_classes' => false]);

        if (! is_array($decoded)
            || ! isset($decoded['data'], $decoded['expires'])
            || ! is_string($decoded['data'])
            || ! is_int($decoded['expires'])
            || $this->currentTime() > $decoded['expires']) {
            return '';
        }

        return $decoded['data'];
    }

    public function write(string $sessionId, string $data): bool
    {
        $value = serialize([
            'data' => $data,
            'expires' => $this->availableAt($this->minutes * 60),
        ]);

        $this->queueCookie($this->cookie->make($sessionId, $value, $this->expireOnClose ? 0 : $this->minutes));

        return true;
    }

    public function destroy(string $sessionId): bool
    {
        $this->queueCookie($this->cookie->forget($sessionId));

        return true;
    }

    /**
     * Queue the payload cookie for the same host and path as the session ID.
     */
    private function queueCookie(Cookie $cookie): void
    {
        $request = CoroutineContext::get(self::REQUEST_CONTEXT_KEY_PREFIX . spl_object_id($this));

        $this->cookie->queue(SessionCookie::scope($cookie, $request, $this->config));
    }

    public function gc(int $lifetime): int
    {
        return 0;
    }

    /**
     * Set the request instance.
     */
    public function setRequest(Request $request): void
    {
        CoroutineContext::set(self::REQUEST_CONTEXT_KEY_PREFIX . spl_object_id($this), $request);
    }

    /**
     * Get the request instance for the current coroutine.
     */
    protected function getRequest(): Request
    {
        return CoroutineContext::get(self::REQUEST_CONTEXT_KEY_PREFIX . spl_object_id($this));
    }
}
