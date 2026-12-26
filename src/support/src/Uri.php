<?php

declare(strict_types=1);

namespace Hypervel\Support;

use BackedEnum;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Contracts\Routing\UrlGenerator;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Http\RedirectResponse;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Dumpable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\Tappable;
use InvalidArgumentException;
use JsonSerializable;
use League\Uri\Contracts\UriInterface;
use League\Uri\Uri as LeagueUri;
use RuntimeException;
use SensitiveParameter;
use Stringable as BaseStringable;

use function array_is_list;
use function array_unique;
use function array_values;
use function explode;
use function is_array;
use function is_null;
use function preg_last_error_msg;
use function preg_replace_callback;
use function str_contains;
use function trim;

class Uri implements Htmlable, JsonSerializable, Responsable, BaseStringable
{
    use Conditionable;
    use Dumpable;
    use Macroable;
    use Tappable;

    /**
     * The URI instance.
     */
    protected UriInterface $uri;

    /**
     * The URL generator resolver.
     */
    protected static ?Closure $urlGeneratorResolver = null;

    /**
     * Create a new parsed URI instance.
     */
    public function __construct(string|BaseStringable|UriInterface $uri = '')
    {
        $this->uri = $uri instanceof UriInterface ? $uri : LeagueUri::new(static::normalizeAuthorityBackslashes((string) $uri));
    }

    /**
     * Convert backslashes delimiting the URI authority into forward slashes, as browsers do.
     */
    protected static function normalizeAuthorityBackslashes(string $uri): string
    {
        if (! str_contains($uri, '\\')) {
            return $uri;
        }

        return preg_replace_callback(
            '/^((?:https?|wss?|ftp):)([\/\\\]+)([^\/\\\?#]*)(\\\?)/i',
            static fn (array $matches): string => $matches[1]
                . (str_contains($matches[2], '\\') ? '//' : $matches[2])
                . $matches[3]
                . ($matches[4] === '' ? '' : '/'),
            $uri,
            1,
        ) ?? throw new RuntimeException(preg_last_error_msg());
    }

    /**
     * Create a new URI instance.
     */
    public static function of(string|BaseStringable|UriInterface $uri = ''): static
    {
        return new static($uri);
    }

    /**
     * Get a URI instance of an absolute URL for the given path.
     */
    public static function to(string $path): static
    {
        return new static(static::urlGenerator()->to($path));
    }

    /**
     * Get a URI instance for a named route.
     *
     * @throws InvalidArgumentException
     */
    public static function route(BackedEnum|string $name, mixed $parameters = [], bool $absolute = true): static
    {
        return new static(static::urlGenerator()->route($name, $parameters, $absolute));
    }

    /**
     * Create a signed route URI instance for a named route.
     *
     * @throws InvalidArgumentException
     */
    public static function signedRoute(BackedEnum|string $name, mixed $parameters = [], DateInterval|DateTimeInterface|int|null $expiration = null, bool $absolute = true): static
    {
        return new static(static::urlGenerator()->signedRoute($name, $parameters, $expiration, $absolute));
    }

    /**
     * Create a temporary signed route URI instance for a named route.
     */
    public static function temporarySignedRoute(BackedEnum|string $name, DateInterval|DateTimeInterface|int $expiration, mixed $parameters = [], bool $absolute = true): static
    {
        return static::signedRoute($name, $parameters, $expiration, $absolute);
    }

    /**
     * Get a URI instance for a controller action.
     *
     * @param array<int, string>|string $action
     *
     * @throws InvalidArgumentException
     */
    public static function action(array|string $action, mixed $parameters = [], bool $absolute = true): static
    {
        return new static(static::urlGenerator()->action($action, $parameters, $absolute));
    }

    /**
     * Get the URI's authority.
     */
    public function authority(): ?string
    {
        return $this->uri->getAuthority();
    }

    /**
     * Get the URI's scheme.
     */
    public function scheme(): ?string
    {
        return $this->uri->getScheme();
    }

    /**
     * Get the user from the URI.
     */
    public function user(bool $withPassword = false): ?string
    {
        return $withPassword
            ? $this->uri->getUserInfo()
            : $this->uri->getUsername();
    }

    /**
     * Get the password from the URI.
     */
    public function password(): ?string
    {
        return $this->uri->getPassword();
    }

    /**
     * Get the URI's host.
     */
    public function host(): ?string
    {
        return $this->uri->getHost();
    }

    /**
     * Get the URI's port.
     */
    public function port(): ?int
    {
        return $this->uri->getPort();
    }

    /**
     * Get the URI's origin.
     *
     * Opaque origins, such as those of relative or "mailto:" URIs, are returned as null.
     */
    public function origin(): ?string
    {
        $uri = $this->uri instanceof LeagueUri ? $this->uri : LeagueUri::new($this->value());

        return $uri->getOrigin();
    }

    /**
     * Get the URI's path.
     *
     * Empty or missing paths are returned as a single "/".
     *
     * @return non-empty-string
     */
    public function path(): string
    {
        $path = trim((string) $this->uri->getPath(), '/');

        return $path === '' ? '/' : $path;
    }

    /**
     * Get the URI's path segments.
     *
     * Empty or missing paths are returned as an empty collection.
     *
     * @return Collection<int, string>
     */
    public function pathSegments(): Collection
    {
        $path = $this->path();

        return $path === '/' ? new Collection : new Collection(explode('/', $path));
    }

    /**
     * Get the URI's query string.
     */
    public function query(): UriQueryString
    {
        return new UriQueryString($this);
    }

    /**
     * Get the URI's fragment.
     */
    public function fragment(): ?string
    {
        return $this->uri->getFragment();
    }

    /**
     * Specify the scheme of the URI.
     */
    public function withScheme(string|BaseStringable $scheme): static
    {
        return new static($this->uri->withScheme($scheme));
    }

    /**
     * Specify the user and password for the URI.
     */
    public function withUser(string|BaseStringable|null $user, #[SensitiveParameter] string|BaseStringable|null $password = null): static
    {
        return new static($this->uri->withUserInfo($user, $password));
    }

    /**
     * Specify the host of the URI.
     */
    public function withHost(string|BaseStringable $host): static
    {
        return new static($this->uri->withHost($host));
    }

    /**
     * Specify the port of the URI.
     */
    public function withPort(?int $port): static
    {
        return new static($this->uri->withPort($port));
    }

    /**
     * Specify the path of the URI.
     */
    public function withPath(string|BaseStringable $path): static
    {
        return new static($this->uri->withPath(Str::start((string) $path, '/')));
    }

    /**
     * Merge new query parameters into the URI.
     *
     * @param array<array-key, mixed> $query
     */
    public function withQuery(array $query, bool $merge = true): static
    {
        foreach ($query as $key => $value) {
            if ($value instanceof UrlRoutable) {
                $query[$key] = $value->getRouteKey();
            }
        }

        if ($merge) {
            $mergedQuery = $this->query()->all();

            foreach ($query as $key => $value) {
                Arr::set($mergedQuery, $key, $value);
            }

            $newQuery = $mergedQuery;
        } else {
            $newQuery = [];

            foreach ($query as $key => $value) {
                Arr::set($newQuery, $key, $value);
            }
        }

        return new static($this->uri->withQuery(Arr::query($newQuery) ?: null));
    }

    /**
     * Merge new query parameters into the URI if they are not already in the query string.
     *
     * @param array<array-key, mixed> $query
     */
    public function withQueryIfMissing(array $query): static
    {
        $currentQuery = $this->query();

        foreach ($query as $key => $value) {
            if (! $currentQuery->missing($key)) {
                Arr::forget($query, $key);
            }
        }

        return $this->withQuery($query);
    }

    /**
     * Push a value onto the end of a query string parameter that is a list.
     */
    public function pushOntoQuery(string $key, mixed $value): static
    {
        $currentValue = $this->query()->all();

        // Follow the same dotted path as withQuery without expanding wildcards.
        foreach (explode('.', $key) as $segment) {
            $currentValue = is_array($currentValue) ? ($currentValue[$segment] ?? null) : null;
        }

        $values = Arr::wrap($value);

        return $this->withQuery([$key => match (true) {
            is_array($currentValue) && array_is_list($currentValue) => array_values(array_unique([...$currentValue, ...$values])),
            is_array($currentValue) => [...$currentValue, ...$values],
            ! is_null($currentValue) => [$currentValue, ...$values],
            default => $values,
        }]);
    }

    /**
     * Remove the given query parameters from the URI.
     *
     * @param array<array-key, array-key>|string $keys
     */
    public function withoutQuery(array|string $keys): static
    {
        return $this->replaceQuery(Arr::except($this->query()->all(), $keys));
    }

    /**
     * Specify new query parameters for the URI.
     *
     * @param array<array-key, mixed> $query
     */
    public function replaceQuery(array $query): static
    {
        return $this->withQuery($query, merge: false);
    }

    /**
     * Specify the fragment of the URI.
     */
    public function withFragment(string $fragment): static
    {
        return new static($this->uri->withFragment($fragment));
    }

    /**
     * Remove the fragment from the URI.
     */
    public function withoutFragment(): static
    {
        return new static($this->uri->withFragment(null));
    }

    /**
     * Create a redirect HTTP response for the given URI.
     *
     * @param array<string, mixed> $headers
     */
    public function redirect(int $status = 302, array $headers = []): RedirectResponse
    {
        return new RedirectResponse($this->value(), $status, $headers);
    }

    /**
     * Get the URI as a Stringable instance.
     */
    public function toStringable(): Stringable
    {
        return new Stringable($this->value());
    }

    /**
     * Create an HTTP response that represents the URI object.
     */
    public function toResponse(mixed $request): RedirectResponse
    {
        return new RedirectResponse($this->value());
    }

    /**
     * Get the URI as a string of HTML.
     */
    public function toHtml(): string
    {
        return $this->value();
    }

    /**
     * Get the decoded string representation of the URI.
     */
    public function decode(): string
    {
        if (empty($this->query()->toArray())) {
            return $this->value();
        }

        return Str::replace($this->query()->value(), $this->query()->decode(), $this->value());
    }

    /**
     * Get the string representation of the URI.
     */
    public function value(): string
    {
        return $this->toString();
    }

    /**
     * Get the string representation of the URI.
     */
    public function toString(): string
    {
        return $this->uri->toString();
    }

    /**
     * Determine if the URI is currently an empty string.
     */
    public function isEmpty(): bool
    {
        return trim($this->value()) === '';
    }

    /**
     * Determine if the URI is not an empty string.
     */
    public function isNotEmpty(): bool
    {
        return ! $this->isEmpty();
    }

    /**
     * Dump the string representation of the URI.
     *
     * @return $this
     */
    public function dump(mixed ...$args): static
    {
        dump($this->value(), ...$args);

        return $this;
    }

    /**
     * Get the URL generator from the resolver.
     *
     * @throws RuntimeException
     */
    protected static function urlGenerator(): UrlGenerator
    {
        return (static::$urlGeneratorResolver ?? throw new RuntimeException('The URL generator resolver has not been set.'))();
    }

    /**
     * Set the URL generator resolver.
     *
     * The resolver persists in a static property for the worker lifetime
     * and is used by every subsequent URI route/action helper.
     */
    #[BootOnly]
    public static function setUrlGeneratorResolver(Closure $urlGeneratorResolver): void
    {
        static::$urlGeneratorResolver = $urlGeneratorResolver;
    }

    /**
     * Get the underlying URI instance.
     */
    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    /**
     * Convert the object into a value that is JSON serializable.
     */
    public function jsonSerialize(): string
    {
        return $this->value();
    }

    /**
     * Get the string representation of the URI.
     */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$urlGeneratorResolver = null;
        static::flushMacros();
    }
}
