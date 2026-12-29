<?php

declare(strict_types=1);

namespace Hypervel\Cookie\Middleware;

use Closure;
use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Contracts\Encryption\Encrypter as EncrypterContract;
use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Symfony\Component\HttpFoundation\Response;

use function array_merge;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_string;

class EncryptCookies
{
    /**
     * The names of the cookies that should not be encrypted.
     *
     * @var array<int, string>
     */
    protected array $except = [];

    /**
     * The globally ignored cookies that should not be encrypted.
     *
     * @var array<int, string>
     */
    protected static array $neverEncrypt = [];

    /**
     * The cookies that should be encrypted (opt-in mode).
     *
     * When non-empty, only these cookies will be encrypted and
     * the $except and $neverEncrypt lists are ignored.
     *
     * @var array<int, string>
     */
    protected static array $onlyEncrypt = [];

    public function __construct(
        protected EncrypterContract $encrypter,
    ) {
    }

    /**
     * Disable encryption for the given cookie name(s).
     *
     * On the shared middleware, the list persists for the worker's lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string>|string $name
     */
    #[BootOnly(whenShared: true)]
    public function disableFor(array|string $name): void
    {
        $this->except = array_merge($this->except, (array) $name);
    }

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->encrypt($next($this->decrypt($request)));
    }

    /**
     * Decrypt the cookies on the request.
     */
    protected function decrypt(Request $request): Request
    {
        $decrypted = [];

        foreach ($request->cookies->all() as $key => $cookie) {
            $key = (string) $key;

            if ($this->isDisabled($key)) {
                continue;
            }

            try {
                $keys ??= $this->encrypter->getAllKeys();
                $value = $this->decryptCookie($key, $cookie, $keys);

                $request->cookies->set($key, $value);

                if (is_string($value)) {
                    $decrypted[$key] = true;
                }
            } catch (DecryptException) {
                $request->cookies->set($key, null);
            }
        }

        $request->attributes->set(self::class, $decrypted);

        return $request;
    }

    /**
     * @param array<array-key, mixed>|string $cookie
     * @param non-empty-list<string> $keys
     * @return null|array<array-key, mixed>|string
     */
    protected function decryptCookie(string $name, array|string $cookie, array $keys): array|string|null
    {
        if (is_string($cookie)) {
            return CookieValuePrefix::validate($name, $this->encrypter->decryptString($cookie), $keys);
        }

        $decrypted = [];

        foreach ($cookie as $key => $value) {
            if (is_string($value) || is_array($value)) {
                $decrypted[$key] = $this->decryptCookie("{$name}[{$key}]", $value, $keys);
            }
        }

        return $decrypted;
    }

    /**
     * Encrypt the cookies on an outgoing response.
     */
    protected function encrypt(Response $response): Response
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();

            if ($this->isDisabled($name) || ($value = $cookie->getValue()) === null) {
                continue;
            }

            $key ??= $this->encrypter->getKey();
            $encrypted = $this->encrypter->encryptString(CookieValuePrefix::create($name, $key) . $value);
            $response->headers->setCookie($cookie->withValue($encrypted));
        }

        return $response;
    }

    /**
     * Determine whether encryption has been disabled for the given cookie.
     */
    public function isDisabled(string $name): bool
    {
        if (static::$onlyEncrypt !== []) {
            return ! in_array($name, static::$onlyEncrypt, true);
        }

        return in_array($name, $this->except, true) || in_array($name, static::$neverEncrypt, true);
    }

    /**
     * Indicate that the given cookies should never be encrypted.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string>|string $cookies
     */
    #[BootOnly]
    public static function except(array|string $cookies): void
    {
        static::$neverEncrypt = array_values(array_unique(
            array_merge(static::$neverEncrypt, Arr::wrap($cookies))
        ));
    }

    /**
     * Indicate that only the given cookies should be encrypted.
     *
     * When set, all other cookies pass through unencrypted.
     * Takes precedence over except() and the $except property.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string>|string $cookies
     */
    #[BootOnly]
    public static function only(array|string $cookies): void
    {
        static::$onlyEncrypt = array_values(array_unique(
            array_merge(static::$onlyEncrypt, Arr::wrap($cookies))
        ));
    }

    /**
     * Determine if only listed cookies are encrypted.
     */
    public static function encryptsOnlyListedCookies(): bool
    {
        return static::$onlyEncrypt !== [];
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$neverEncrypt = [];
        static::$onlyEncrypt = [];
    }
}
