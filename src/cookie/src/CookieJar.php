<?php

declare(strict_types=1);

namespace Hypervel\Cookie;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Cookie\QueueingFactory as JarContract;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Traits\Macroable;
use Symfony\Component\HttpFoundation\Cookie;
use UnitEnum;

use function array_last;
use function Hypervel\Support\enum_value;
use function is_null;
use function is_string;

class CookieJar implements JarContract
{
    use InteractsWithTime;
    use Macroable;

    /**
     * Context key for the queued cookies.
     */
    protected const string QUEUE_CONTEXT_KEY = '__cookie.queue';

    /**
     * The default path (if specified).
     */
    protected string $path = '/';

    /**
     * The default domain (if specified).
     */
    protected ?string $domain = null;

    /**
     * The default secure setting (defaults to null).
     */
    protected ?bool $secure = null;

    /**
     * The default SameSite option (defaults to lax).
     *
     * @var null|''|'lax'|'none'|'strict'
     */
    protected ?string $sameSite = Cookie::SAMESITE_LAX;

    /**
     * Determine if a cookie exists in the current request.
     */
    public function has(UnitEnum|string $key): bool
    {
        return ! is_null($this->get($key));
    }

    /**
     * Get a cookie value from the current request.
     */
    public function get(UnitEnum|string $key, string|array|null $default = null): string|array|null
    {
        $request = RequestContext::getOrNull();

        if ($request === null) {
            return $default;
        }

        // @phpstan-ignore return.type (request cookies are strings or arrays)
        return $request->cookie(
            $key instanceof UnitEnum ? (string) enum_value($key) : $key,
            $default
        );
    }

    /**
     * Get a string cookie authenticated by this request's encryption middleware.
     */
    public function getDecrypted(UnitEnum|string $name): ?string
    {
        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;
        $request = RequestContext::getOrNull();
        $value = isset($request?->attributes->get(EncryptCookies::class)[$name]) ? $request->cookie($name) : null;

        return is_string($value) ? $value : null;
    }

    /**
     * Create a new cookie instance.
     */
    public function make(UnitEnum|string $name, ?string $value, int $minutes = 0, ?string $path = null, ?string $domain = null, ?bool $secure = null, bool $httpOnly = true, bool $raw = false, ?string $sameSite = null): Cookie
    {
        [$path, $domain, $secure, $sameSite] = $this->getPathAndDomain($path, $domain, $secure, $sameSite);

        $time = ($minutes === 0) ? 0 : $this->availableAt($minutes * 60);

        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;

        return new Cookie($name, $value, $time, $path, $domain, $secure, $httpOnly, $raw, $sameSite);
    }

    /**
     * Create a cookie that lasts "forever" (400 days).
     *
     * This matches the recommended browser cookie lifetime limit.
     *
     * @see https://datatracker.ietf.org/doc/draft-ietf-httpbis-rfc6265bis/#section-5.5
     */
    public function forever(UnitEnum|string $name, string $value, ?string $path = null, ?string $domain = null, ?bool $secure = null, bool $httpOnly = true, bool $raw = false, ?string $sameSite = null): Cookie
    {
        return $this->make($name, $value, 576000, $path, $domain, $secure, $httpOnly, $raw, $sameSite);
    }

    /**
     * Expire the given cookie.
     */
    public function forget(UnitEnum|string $name, ?string $path = null, ?string $domain = null): Cookie
    {
        return $this->make($name, null, -2628000, $path, $domain);
    }

    /**
     * Determine if a cookie has been queued.
     */
    public function hasQueued(UnitEnum|string $key, ?string $path = null): bool
    {
        return ! is_null($this->queued($key, null, $path));
    }

    /**
     * Get the last cookie queued for the given name and optional path.
     */
    public function queued(UnitEnum|string $key, mixed $default = null, ?string $path = null): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;
        $paths = $this->getQueuedCookiesRaw()[$key] ?? [];
        $domains = $path === null ? array_last($paths) : ($paths[$path] ?? null);

        return $domains === null ? value($default) : array_last($domains);
    }

    /**
     * Queue a cookie to send with the next response.
     */
    public function queue(mixed ...$parameters): void
    {
        if (isset($parameters[0]) && $parameters[0] instanceof Cookie) {
            $cookie = $parameters[0];
        } else {
            $cookie = $this->make(...$parameters);
        }

        $name = $cookie->getName();
        $path = $cookie->getPath();
        $domain = $cookie->getDomain() ?? '';
        $cookies = $this->getQueuedCookiesRaw();
        $domains = $cookies[$name][$path] ?? [];

        // Move replacements to the end for both forms of queued().
        unset($cookies[$name][$path], $domains[$domain]);
        $domains[$domain] = $cookie;
        $cookies[$name][$path] = $domains;

        $this->setQueuedCookies($cookies);
    }

    /**
     * Queue a cookie to expire with the next response.
     */
    public function expire(UnitEnum|string $name, ?string $path = null, ?string $domain = null): void
    {
        $this->queue($this->forget($name, $path, $domain));
    }

    /**
     * Remove a cookie from the queue.
     */
    public function unqueue(UnitEnum|string $name, ?string $path = null): void
    {
        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;

        $cookies = $this->getQueuedCookiesRaw();

        if ($path === null) {
            unset($cookies[$name]);

            $this->setQueuedCookies($cookies);
            return;
        }

        unset($cookies[$name][$path]);

        if (empty($cookies[$name])) {
            unset($cookies[$name]);
        }

        $this->setQueuedCookies($cookies);
    }

    /**
     * Get the path and domain, or the default values.
     *
     * @param null|''|'lax'|'none'|'strict' $sameSite
     * @return array{string, ?string, ?bool, null|''|'lax'|'none'|'strict'}
     */
    protected function getPathAndDomain(?string $path, ?string $domain, ?bool $secure = null, ?string $sameSite = null): array
    {
        // An empty domain or SameSite omits that attribute. Only null inherits the jar's default.
        return [$path ?: $this->path, $domain ?? $this->domain, $secure ?? $this->secure, $sameSite ?? $this->sameSite];
    }

    /**
     * Set the default path and domain for the jar.
     *
     * The defaults persist on the worker-lifetime singleton;
     * per-request mutation races across coroutines and affects every
     * subsequent request.
     *
     * @param null|''|'lax'|'none'|'strict' $sameSite
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setDefaultPathAndDomain(string $path, ?string $domain, ?bool $secure = null, ?string $sameSite = Cookie::SAMESITE_LAX): static
    {
        [$this->path, $this->domain, $this->secure, $this->sameSite] = [$path, $domain, $secure, $sameSite];

        return $this;
    }

    /**
     * Get the cookies which have been queued for the next request.
     */
    public function getQueuedCookies(): array
    {
        return Arr::flatten($this->getQueuedCookiesRaw());
    }

    /**
     * Flush the cookies which have been queued for the next request.
     *
     * @return $this
     */
    public function flushQueuedCookies(): static
    {
        $this->setQueuedCookies([]);

        return $this;
    }

    /**
     * Get queued cookies keyed by name, path and domain.
     *
     * @return array<array-key, array<array-key, non-empty-array<array-key, Cookie>>>
     */
    protected function getQueuedCookiesRaw(): array
    {
        return CoroutineContext::get(self::QUEUE_CONTEXT_KEY, []);
    }

    /**
     * Set the queued cookies in the coroutine context.
     *
     * @param array<array-key, array<array-key, non-empty-array<array-key, Cookie>>> $cookies
     */
    protected function setQueuedCookies(array $cookies): void
    {
        CoroutineContext::set(self::QUEUE_CONTEXT_KEY, $cookies);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
