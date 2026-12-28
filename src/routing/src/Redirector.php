<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BackedEnum;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Http\RedirectResponse;
use Hypervel\Session\Store as SessionStore;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Uri;

class Redirector
{
    use Macroable;

    /**
     * The URL generator instance.
     */
    protected UrlGenerator $generator;

    /**
     * The session store instance.
     */
    protected SessionStore $session;

    /**
     * Create a new Redirector instance.
     */
    public function __construct(UrlGenerator $generator)
    {
        $this->generator = $generator;
    }

    /**
     * Create a new redirect response to the previous location.
     *
     * @param array<string, mixed> $headers
     */
    public function back(int $status = 302, array $headers = [], false|string $fallback = false, bool $enforceSameOrigin = true): RedirectResponse
    {
        $redirect = $this->createRedirect($this->generator->previous($fallback), $status, $headers);

        return $enforceSameOrigin
            ? $redirect->enforceSameOrigin($this->generator->to($fallback ?: '/'))
            : $redirect;
    }

    /**
     * Create a new redirect response to the current URI.
     *
     * @param array<string, mixed> $headers
     */
    public function refresh(int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->to($this->generator->getRequest()->path(), $status, $headers);
    }

    /**
     * Redirect a guest and remember the return URL when a session store is available.
     *
     * @param array<string, mixed> $headers
     */
    public function guest(Uri|string $path, int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse
    {
        if (! isset($this->session)) {
            return $this->to($path, $status, $headers, $secure);
        }

        $request = $this->generator->getRequest();

        $intended = $request->isMethod('GET') && $request->route() && ! $request->expectsJson()
            ? $this->generator->full()
            : $this->generator->inferredPreviousUrl(enforceSameOrigin: true);

        if ($intended !== null) {
            $this->setIntendedUrl($intended);
        } else {
            $this->session->forget('url.intended');
        }

        return $this->to($path, $status, $headers, $secure);
    }

    /**
     * Create a new redirect response to the previously intended location.
     *
     * @param (Closure(): string)|string $default
     * @param array<string, mixed> $headers
     */
    public function intended(Closure|string $default = '/', int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse
    {
        $path = isset($this->session) ? $this->session->pull('url.intended') : null;

        return $this->to($path ?? value($default), $status, $headers, $secure);
    }

    /**
     * Create a new redirect response to the given path.
     *
     * @param array<string, mixed> $headers
     */
    public function to(Uri|string $path, int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse
    {
        return $this->createRedirect($this->generator->to((string) $path, [], $secure), $status, $headers);
    }

    /**
     * Create a new redirect response to an external URL (no validation).
     *
     * @param array<string, mixed> $headers
     */
    public function away(Uri|string $path, int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->createRedirect((string) $path, $status, $headers);
    }

    /**
     * Create a new redirect response to the given HTTPS path.
     *
     * @param array<string, mixed> $headers
     */
    public function secure(Uri|string $path, int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->to($path, $status, $headers, true);
    }

    /**
     * Create a new redirect response to a named route.
     *
     * @param array<string, mixed> $headers
     */
    public function route(BackedEnum|string $route, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->to($this->generator->route($route, $parameters), $status, $headers);
    }

    /**
     * Create a new redirect response to a signed named route.
     *
     * @param array<string, mixed> $headers
     */
    public function signedRoute(BackedEnum|string $route, mixed $parameters = [], DateInterval|DateTimeInterface|int|null $expiration = null, int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->to($this->generator->signedRoute($route, $parameters, $expiration), $status, $headers);
    }

    /**
     * Create a new redirect response to a temporary signed named route.
     *
     * @param array<string, mixed> $headers
     */
    public function temporarySignedRoute(BackedEnum|string $route, DateInterval|DateTimeInterface|int $expiration, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->to($this->generator->temporarySignedRoute($route, $expiration, $parameters), $status, $headers);
    }

    /**
     * Create a new redirect response to a controller action.
     *
     * @param array<int, string>|string $action
     * @param array<string, mixed> $headers
     */
    public function action(array|string $action, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->to($this->generator->action($action, $parameters), $status, $headers);
    }

    /**
     * Create a new redirect response.
     *
     * @param array<string, mixed> $headers
     */
    protected function createRedirect(string $path, int $status, array $headers): RedirectResponse
    {
        return tap(new RedirectResponse($path, $status, $headers), function ($redirect) {
            if (isset($this->session)) {
                $redirect->setSession($this->session);
            }

            $redirect->setRequest($this->generator->getRequest());
        });
    }

    /**
     * Get the URL generator instance.
     */
    public function getUrlGenerator(): UrlGenerator
    {
        return $this->generator;
    }

    /**
     * Set the active session store.
     *
     * Mutates the worker-shared Redirector while concurrent coroutines
     * may still hold or use the previous session store.
     */
    #[BootOnly(whenShared: true)]
    public function setSession(SessionStore $session): void
    {
        $this->session = $session;
    }

    /**
     * Get the "intended" URL from the session.
     */
    public function getIntendedUrl(): ?string
    {
        return $this->session->get('url.intended');
    }

    /**
     * Set the "intended" URL in the session.
     *
     * @return $this
     */
    public function setIntendedUrl(string $url): static
    {
        $this->session->put('url.intended', $url);

        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
