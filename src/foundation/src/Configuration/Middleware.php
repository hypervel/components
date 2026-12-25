<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Configuration;

use Closure;
use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Hypervel\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Hypervel\Foundation\Http\Middleware\TrimStrings;
use Hypervel\Http\Middleware\TrustHosts;
use Hypervel\Http\Middleware\TrustProxies;
use Hypervel\Http\Request;
use Hypervel\Routing\Middleware\ValidateSignature;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;

use function array_diff;
use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function is_null;

class Middleware
{
    /**
     * The user defined global middleware stack.
     *
     * @var null|array<int, string>
     */
    protected ?array $global = null;

    /**
     * The middleware that should be prepended to the global middleware stack.
     *
     * @var array<int, string>
     */
    protected array $prepends = [];

    /**
     * The middleware that should be appended to the global middleware stack.
     *
     * @var array<int, string>
     */
    protected array $appends = [];

    /**
     * The middleware that should be removed from the global middleware stack.
     *
     * @var array<int, string>
     */
    protected array $removals = [];

    /**
     * The middleware that should be replaced in the global middleware stack.
     *
     * @var array<string, array<int, string>|string>
     */
    protected array $replacements = [];

    /**
     * The user defined middleware groups.
     *
     * @var array<string, array<int, string>>
     */
    protected array $groups = [];

    /**
     * The middleware that should be prepended to the specified groups.
     *
     * @var array<string, array<int, string>>
     */
    protected array $groupPrepends = [];

    /**
     * The middleware that should be appended to the specified groups.
     *
     * @var array<string, array<int, string>>
     */
    protected array $groupAppends = [];

    /**
     * The middleware that should be removed from the specified groups.
     *
     * @var array<string, array<int, string>>
     */
    protected array $groupRemovals = [];

    /**
     * The middleware that should be replaced in the specified groups.
     *
     * @var array<string, array<string, array<int, string>|string>>
     */
    protected array $groupReplacements = [];

    /**
     * Indicates if the "trust hosts" middleware is enabled.
     */
    protected bool $trustHosts = false;

    /**
     * Indicates if Sanctum's frontend state middleware is enabled.
     */
    protected bool $statefulApi = false;

    /**
     * Indicates the API middleware group's rate limiter.
     */
    protected ?string $apiLimiter = null;

    /**
     * Indicates if sessions should be authenticated for the "web" middleware group.
     */
    protected bool $authenticatedSessions = false;

    /**
     * The custom middleware aliases.
     *
     * @var array<string, Closure|string>
     */
    protected array $customAliases = [];

    /**
     * The custom middleware priority definition.
     *
     * @var array<int, string>
     */
    protected array $priority = [];

    /**
     * The middleware to prepend to the middleware priority definition.
     *
     * @var array<string, array<int, string>|string>
     */
    protected array $prependPriority = [];

    /**
     * The middleware to append to the middleware priority definition.
     *
     * @var array<string, array<int, string>|string>
     */
    protected array $appendPriority = [];

    /**
     * Prepend middleware to the application's global middleware stack.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function prepend(array|string $middleware): static
    {
        $this->prepends = array_merge(
            Arr::wrap($middleware),
            $this->prepends
        );

        return $this;
    }

    /**
     * Append middleware to the application's global middleware stack.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function append(array|string $middleware): static
    {
        $this->appends = array_merge(
            $this->appends,
            Arr::wrap($middleware)
        );

        return $this;
    }

    /**
     * Remove middleware from the application's global middleware stack.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function remove(array|string $middleware): static
    {
        $this->removals = array_merge(
            $this->removals,
            Arr::wrap($middleware)
        );

        return $this;
    }

    /**
     * Specify a middleware that should be replaced with another middleware.
     *
     * @param array<int, string>|string $replace
     * @return $this
     */
    public function replace(string $search, array|string $replace): static
    {
        $this->replacements[$search] = $replace;

        return $this;
    }

    /**
     * Insert middleware before the given middleware in the global middleware stack.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function insertBefore(string $search, array|string $middleware): static
    {
        return $this->replace($search, array_merge(
            Arr::wrap($middleware),
            Arr::wrap($this->replacements[$search] ?? $search)
        ));
    }

    /**
     * Insert middleware after the given middleware in the global middleware stack.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function insertAfter(string $search, array|string $middleware): static
    {
        return $this->replace($search, array_merge(
            Arr::wrap($this->replacements[$search] ?? $search),
            Arr::wrap($middleware)
        ));
    }

    /**
     * Define the global middleware for the application.
     *
     * @param array<int, string> $middleware
     * @return $this
     */
    public function use(array $middleware): static
    {
        $this->global = $middleware;

        return $this;
    }

    /**
     * Define a middleware group.
     *
     * @param array<int, string> $middleware
     * @return $this
     */
    public function group(string $group, array $middleware): static
    {
        $this->groups[$group] = $middleware;

        return $this;
    }

    /**
     * Prepend the given middleware to the specified group.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function prependToGroup(string $group, array|string $middleware): static
    {
        $this->groupPrepends[$group] = array_merge(
            Arr::wrap($middleware),
            $this->groupPrepends[$group] ?? []
        );

        return $this;
    }

    /**
     * Append the given middleware to the specified group.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function appendToGroup(string $group, array|string $middleware): static
    {
        $this->groupAppends[$group] = array_merge(
            $this->groupAppends[$group] ?? [],
            Arr::wrap($middleware)
        );

        return $this;
    }

    /**
     * Remove the given middleware from the specified group.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function removeFromGroup(string $group, array|string $middleware): static
    {
        $this->groupRemovals[$group] = array_merge(
            Arr::wrap($middleware),
            $this->groupRemovals[$group] ?? []
        );

        return $this;
    }

    /**
     * Replace the given middleware in the specified group with another middleware.
     *
     * @param array<int, string>|string $replace
     * @return $this
     */
    public function replaceInGroup(string $group, string $search, array|string $replace): static
    {
        $this->groupReplacements[$group][$search] = $replace;

        return $this;
    }

    /**
     * Insert middleware before the given middleware in the specified group.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function insertBeforeInGroup(string $group, string $search, array|string $middleware): static
    {
        return $this->replaceInGroup($group, $search, array_merge(
            Arr::wrap($middleware),
            Arr::wrap($this->groupReplacements[$group][$search] ?? $search)
        ));
    }

    /**
     * Insert middleware after the given middleware in the specified group.
     *
     * @param array<int, string>|string $middleware
     * @return $this
     */
    public function insertAfterInGroup(string $group, string $search, array|string $middleware): static
    {
        return $this->replaceInGroup($group, $search, array_merge(
            Arr::wrap($this->groupReplacements[$group][$search] ?? $search),
            Arr::wrap($middleware)
        ));
    }

    /**
     * Modify the middleware in the "web" group.
     *
     * @param array<int, string>|string $append
     * @param array<int, string>|string $prepend
     * @param array<int, string>|string $remove
     * @param array<string, array<int, string>|string> $replace
     * @return $this
     */
    public function web(array|string $append = [], array|string $prepend = [], array|string $remove = [], array $replace = []): static
    {
        return $this->modifyGroup('web', $append, $prepend, $remove, $replace);
    }

    /**
     * Modify the middleware in the "api" group.
     *
     * @param array<int, string>|string $append
     * @param array<int, string>|string $prepend
     * @param array<int, string>|string $remove
     * @param array<string, array<int, string>|string> $replace
     * @return $this
     */
    public function api(array|string $append = [], array|string $prepend = [], array|string $remove = [], array $replace = []): static
    {
        return $this->modifyGroup('api', $append, $prepend, $remove, $replace);
    }

    /**
     * Modify the middleware in the given group.
     *
     * @param array<int, string>|string $append
     * @param array<int, string>|string $prepend
     * @param array<int, string>|string $remove
     * @param array<string, array<int, string>|string> $replace
     * @return $this
     */
    protected function modifyGroup(string $group, array|string $append, array|string $prepend, array|string $remove, array $replace): static
    {
        if (! empty($append)) {
            $this->appendToGroup($group, $append);
        }

        if (! empty($prepend)) {
            $this->prependToGroup($group, $prepend);
        }

        if (! empty($remove)) {
            $this->removeFromGroup($group, $remove);
        }

        if (! empty($replace)) {
            foreach ($replace as $search => $replace) {
                $this->replaceInGroup($group, $search, $replace);
            }
        }

        return $this;
    }

    // Laravel's Folio page middleware methods, pages() and getPageMiddleware(), are omitted.

    /**
     * Register additional middleware aliases.
     *
     * @param array<string, Closure|string> $aliases
     * @return $this
     */
    public function alias(array $aliases): static
    {
        $this->customAliases = $aliases;

        return $this;
    }

    /**
     * Define the middleware priority for the application.
     *
     * @param array<int, string> $priority
     * @return $this
     */
    public function priority(array $priority): static
    {
        $this->priority = $priority;

        return $this;
    }

    /**
     * Prepend middleware to the priority middleware.
     *
     * @param array<int, string>|string $before
     * @return $this
     */
    public function prependToPriorityList(array|string $before, string $prepend): static
    {
        $this->prependPriority[$prepend] = $before;

        return $this;
    }

    /**
     * Append middleware to the priority middleware.
     *
     * @param array<int, string>|string $after
     * @return $this
     */
    public function appendToPriorityList(array|string $after, string $append): static
    {
        $this->appendPriority[$append] = $after;

        return $this;
    }

    /**
     * Get the global middleware.
     *
     * @return list<string>
     */
    public function getGlobalMiddleware(): array
    {
        $middleware = $this->global ?? array_values(array_filter([
            \Hypervel\Http\Middleware\ValidatePathEncoding::class,
            InvokeDeferredCallbacks::class,
            $this->trustHosts ? \Hypervel\Http\Middleware\TrustHosts::class : null,
            \Hypervel\Http\Middleware\TrustProxies::class,
            \Hypervel\Http\Middleware\HandleCors::class,
            \Hypervel\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class,
            \Hypervel\Http\Middleware\ValidatePostSize::class,
            \Hypervel\Foundation\Http\Middleware\TrimStrings::class,
            \Hypervel\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        ]));

        $middleware = Arr::flatten(array_map(function ($middleware) {
            return $this->replacements[$middleware] ?? $middleware;
        }, $middleware));

        return array_values(array_filter(
            array_diff(
                array_unique(array_merge($this->prepends, $middleware, $this->appends)),
                $this->removals
            )
        ));
    }

    /**
     * Get the middleware groups.
     *
     * @return array<string, list<string>>
     */
    public function getMiddlewareGroups(): array
    {
        $middleware = [
            'web' => array_values(array_filter([
                \Hypervel\Cookie\Middleware\EncryptCookies::class,
                \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
                \Hypervel\Session\Middleware\StartSession::class,
                \Hypervel\View\Middleware\ShareErrorsFromSession::class,
                \Hypervel\Foundation\Http\Middleware\PreventRequestForgery::class,
                \Hypervel\Routing\Middleware\SubstituteBindings::class,
                $this->authenticatedSessions ? 'auth.session' : null,
            ])),

            'api' => array_values(array_filter([
                $this->statefulApi ? \Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class : null,
                $this->apiLimiter ? 'throttle:' . $this->apiLimiter : null,
                \Hypervel\Routing\Middleware\SubstituteBindings::class,
            ])),
        ];

        $middleware = array_merge($middleware, $this->groups);

        foreach ($middleware as $group => $groupedMiddleware) {
            $middleware[$group] = Arr::flatten(array_map(function ($groupMiddleware) use ($group) {
                return $this->groupReplacements[$group][$groupMiddleware] ?? $groupMiddleware;
            }, $groupedMiddleware));
        }

        foreach ($this->groupRemovals as $group => $removals) {
            $middleware[$group] = array_values(array_filter(
                array_diff($middleware[$group] ?? [], $removals)
            ));
        }

        foreach ($this->groupPrepends as $group => $prepends) {
            $middleware[$group] = array_values(array_filter(
                array_unique(array_merge($prepends, $middleware[$group] ?? []))
            ));
        }

        foreach ($this->groupAppends as $group => $appends) {
            $middleware[$group] = array_values(array_filter(
                array_unique(array_merge($middleware[$group] ?? [], $appends))
            ));
        }

        return $middleware;
    }

    /**
     * Set the shared login destination for the worker lifetime.
     *
     * Pass null to disable guest redirects.
     *
     * @return $this
     */
    #[BootOnly]
    public function redirectGuestsTo(callable|string|null $redirect): static
    {
        AuthenticationRedirects::redirectGuestsTo($redirect);

        return $this;
    }

    /**
     * Set the shared signed-in destination for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function redirectUsersTo(callable|string $redirect): static
    {
        return $this->redirectTo(users: $redirect);
    }

    /**
     * Configure the shared login and signed-in destinations for the worker lifetime.
     *
     * @return $this
     */
    #[BootOnly]
    public function redirectTo(callable|string|null $guests = null, callable|string|null $users = null): static
    {
        AuthenticationRedirects::redirectTo(guests: $guests, users: $users);

        return $this;
    }

    /**
     * Configure the cookie encryption middleware.
     *
     * The cookie lists persist in static properties for the worker lifetime
     * and apply to every subsequent request.
     *
     * @param array<int, string> $except
     * @param array<int, string> $only
     * @return $this
     */
    #[BootOnly]
    public function encryptCookies(array $except = [], array $only = []): static
    {
        if ($except !== []) {
            EncryptCookies::except($except);
        }

        if ($only !== []) {
            EncryptCookies::only($only);
        }

        return $this;
    }

    /**
     * Configure the request forgery prevention middleware.
     *
     * The settings persist in static properties for the worker lifetime and
     * apply to every subsequent request.
     *
     * @param array<int, string> $except
     * @return $this
     */
    #[BootOnly]
    public function preventRequestForgery(array $except = [], bool $originOnly = false, bool $allowSameSite = false): static
    {
        if (! empty($except)) {
            PreventRequestForgery::except($except);
        }

        PreventRequestForgery::useOriginOnly($originOnly);
        PreventRequestForgery::allowSameSite($allowSameSite);

        return $this;
    }

    // Laravel's deprecated validateCsrfTokens() alias is intentionally not
    // ported. Use preventRequestForgery() instead.

    /**
     * Configure the URL signature validation middleware.
     *
     * The parameter list persists in a static property for the worker lifetime
     * and applies to every subsequent request.
     *
     * @param array<int, string> $except
     * @return $this
     */
    #[BootOnly]
    public function validateSignatures(array $except = []): static
    {
        ValidateSignature::except($except);

        return $this;
    }

    /**
     * Configure the empty string conversion middleware.
     *
     * Skip callbacks persist in a static property for the worker lifetime and
     * run on every subsequent request.
     *
     * @param array<int, (Closure(Request): bool)> $except
     * @return $this
     */
    #[BootOnly]
    public function convertEmptyStringsToNull(array $except = []): static
    {
        (new Collection($except))->each(fn (Closure $callback) => ConvertEmptyStringsToNull::skipWhen($callback));

        return $this;
    }

    /**
     * Configure the string trimming middleware.
     *
     * The exceptions persist in static properties for the worker lifetime and
     * apply to every subsequent request.
     *
     * @param array<int, (Closure(Request): bool)|string> $except
     * @return $this
     */
    #[BootOnly]
    public function trimStrings(array $except = []): static
    {
        $attributes = [];

        foreach ($except as $value) {
            if ($value instanceof Closure) {
                TrimStrings::skipWhen($value);
            } else {
                $attributes[] = $value;
            }
        }

        TrimStrings::except($attributes);

        return $this;
    }

    /**
     * Indicate that the trusted host middleware should be enabled.
     *
     * Given hosts persist in static properties for the worker lifetime and
     * apply to every subsequent request.
     *
     * @param null|array<int, string>|(callable(): array<int, string>) $at
     * @return $this
     */
    #[BootOnly]
    public function trustHosts(array|callable|null $at = null, bool $subdomains = true): static
    {
        $this->trustHosts = true;

        TrustHosts::at($at, $subdomains);

        return $this;
    }

    /**
     * Configure the trusted proxies for the application.
     *
     * Given proxies and headers persist in static properties for the worker
     * lifetime and apply to every subsequent request.
     *
     * @param null|array<int, string>|string $at
     * @param null|int-mask-of<Request::HEADER_*> $headers
     * @return $this
     */
    #[BootOnly]
    public function trustProxies(array|string|null $at = null, ?int $headers = null): static
    {
        if (! is_null($at)) {
            TrustProxies::at($at);
        }

        if (! is_null($headers)) {
            TrustProxies::withHeaders($headers);
        }

        return $this;
    }

    /**
     * Configure the middleware that prevents requests during maintenance mode.
     *
     * The URI list persists in a static property for the worker lifetime and
     * applies to every subsequent request.
     *
     * @param array<int, string> $except
     * @return $this
     */
    #[BootOnly]
    public function preventRequestsDuringMaintenance(array $except = []): static
    {
        PreventRequestsDuringMaintenance::except($except);

        return $this;
    }

    /**
     * Indicate that Sanctum's frontend state middleware should be enabled.
     *
     * @return $this
     */
    public function statefulApi(): static
    {
        $this->statefulApi = true;

        return $this;
    }

    /**
     * Indicate that the API middleware group's throttling middleware should be enabled.
     *
     * @return $this
     */
    public function throttleApi(string $limiter = 'api'): static
    {
        $this->apiLimiter = $limiter;

        return $this;
    }

    // Hypervel selects the rate-limiter store through its config or named
    // limiter registration, so Laravel's middleware-level Redis switch is omitted.

    /**
     * Indicate that sessions should be authenticated for the "web" middleware group.
     *
     * @return $this
     */
    public function authenticateSessions(): static
    {
        $this->authenticatedSessions = true;

        return $this;
    }

    /**
     * Get the middleware aliases.
     *
     * @return array<string, Closure|string>
     */
    public function getMiddlewareAliases(): array
    {
        return array_merge($this->defaultAliases(), $this->customAliases);
    }

    /**
     * Get the default middleware aliases.
     *
     * @return array<string, string>
     */
    protected function defaultAliases(): array
    {
        return [
            'auth' => \Hypervel\Auth\Middleware\Authenticate::class,
            'auth.basic' => \Hypervel\Auth\Middleware\AuthenticateWithBasicAuth::class,
            'auth.guard' => \Hypervel\Auth\Middleware\UseGuard::class,
            'auth.session' => \Hypervel\Session\Middleware\AuthenticateSession::class,
            'cache.headers' => \Hypervel\Http\Middleware\SetCacheHeaders::class,
            'can' => \Hypervel\Auth\Middleware\Authorize::class,
            'guest' => \Hypervel\Auth\Middleware\RedirectIfAuthenticated::class,
            'password.confirm' => \Hypervel\Auth\Middleware\RequirePassword::class,
            'precognitive' => \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            'signed' => \Hypervel\Routing\Middleware\ValidateSignature::class,
            'throttle' => \Hypervel\Routing\Middleware\ThrottleRequests::class,
            'verified' => \Hypervel\Auth\Middleware\EnsureEmailIsVerified::class,
        ];
    }

    /**
     * Get the middleware priority for the application.
     *
     * @return array<int, string>
     */
    public function getMiddlewarePriority(): array
    {
        return $this->priority;
    }

    /**
     * Get the middleware to prepend to the middleware priority definition.
     *
     * @return array<string, array<int, string>|string>
     */
    public function getMiddlewarePriorityPrepends(): array
    {
        return $this->prependPriority;
    }

    /**
     * Get the middleware to append to the middleware priority definition.
     *
     * @return array<string, array<int, string>|string>
     */
    public function getMiddlewarePriorityAppends(): array
    {
        return $this->appendPriority;
    }
}
