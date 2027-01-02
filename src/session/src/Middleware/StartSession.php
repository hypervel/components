<?php

declare(strict_types=1);

namespace Hypervel\Session\Middleware;

use Closure;
use DateTimeInterface;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Cache\Factory as CacheFactoryContract;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Session\Session;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionScope;
use Hypervel\Http\Request;
use Hypervel\Routing\Route;
use Hypervel\Session\SessionManager;
use Hypervel\Session\Store;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\CarbonImmutable;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function is_null;
use function random_int;
use function time;

/**
 * @phpstan-type SessionCookieConfig array{path: string, domain: ?string, secure: ?bool, http_only: bool, same_site: null|''|'lax'|'none'|'strict', partitioned: bool}
 */
class StartSession
{
    /**
     * The callbacks used to configure the session cookie attributes.
     *
     * @var array<int, Closure(Request, SessionCookieConfig): SessionCookieConfig>
     */
    protected static array $sessionCookieCallbacks = [];

    /**
     * Create a new session middleware.
     */
    public function __construct(
        protected SessionManager $manager,
        protected CacheFactoryContract $cache,
        protected ExceptionHandlerContract $exceptionHandler,
    ) {
    }

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->sessionConfigured()) {
            return $next($request);
        }

        $session = $this->getSession($request);

        if ($this->manager->shouldBlock()
            || (($route = $request->route()) instanceof Route && $route->locksFor())) {
            return $this->handleRequestWhileBlocking($request, $session, $next);
        }

        return $this->handleRequestWithoutLock($request, $session, $next);
    }

    /**
     * Save an unlocked session after the exception handler has rendered the response.
     */
    private function handleRequestWithoutLock(Request $request, Session $session, Closure $next): Response
    {
        try {
            return $this->handleStatefulRequest($request, $session, $next);
        } catch (Throwable $failure) {
            if ($request->hasSession() && ! Coroutine::causedByCancellation($failure)) {
                // The handler runs these callbacks on every render in this coroutine.
                $pending = $request;
                $this->exceptionHandler->afterResponse(function (Response $response, Throwable $exception, Request $request) use (&$pending): void {
                    if ($pending !== $request) {
                        return;
                    }

                    $pending = null;
                    $this->saveSessionAfterFailure($request);
                });
            }

            throw $failure;
        }
    }

    /**
     * Handle the given request while holding its session lock.
     */
    protected function handleRequestWhileBlocking(Request $request, Session $session, Closure $next): Response
    {
        $route = $request->route();

        if (! $route instanceof Route) {
            return $this->handleRequestWithoutLock($request, $session, $next);
        }

        $lockFor = $route->locksFor()
            ?: $this->manager->defaultRouteBlockLockSeconds();

        $store = $this->cache->store($this->manager->blockDriver());
        $lock = $store
            ->lock('session:' . $session->getId(), (int) $lockFor)
            ->betweenBlockedAttemptsSleepFor(50);

        return $lock->block(
            $route->waitsFor()
                ?? $this->manager->defaultRouteBlockWaitSeconds(),
            function () use ($request, $session, $next): Response {
                try {
                    return $this->handleStatefulRequest($request, $session, $next);
                } catch (Throwable $failure) {
                    // A deferred write could overwrite the next lock holder's changes.
                    if ($request->hasSession() && ! Coroutine::causedByCancellation($failure)) {
                        $this->saveSessionAfterFailure($request);
                    }

                    throw $failure;
                }
            },
        );
    }

    /**
     * Handle the given request within session state.
     */
    protected function handleStatefulRequest(Request $request, Session $session, Closure $next): Response
    {
        $request->setHypervelSession(
            $this->startSession($request, $session)
        );

        // Exception handlers can access the session outside the middleware pipeline.
        CoroutineContext::set(Store::CONTEXT_KEY, $session);

        $this->collectGarbage($session);

        $response = $next($request);

        $this->storeCurrentUrl($request, $session);

        $this->addCookieToResponse($request, $response, $session);

        $this->saveSession($request);

        return $response;
    }

    /**
     * Start the session for the given request.
     */
    protected function startSession(Request $request, Session $session): Session
    {
        $session->setRequestOnHandler($request);
        $session->start();

        $route = $request->route();

        if ($route instanceof Route && $route->hasReadOnlySession()) {
            $session->markAsReadOnly();
        }

        return $session;
    }

    /**
     * Get the session implementation from the manager.
     */
    public function getSession(Request $request): Session
    {
        $session = $this->manager->driver();
        $session->setId($request->cookies->get($session->getName()));

        return $session;
    }

    /**
     * Remove the garbage from the session if necessary.
     */
    protected function collectGarbage(Session $session): void
    {
        if ($session->isReadOnly()) {
            return;
        }

        $config = $this->manager->getSessionConfig();

        if (SessionManager::usesScheduledGarbageCollection($config)) {
            // Scheduled cleanup cannot reach a database selected only for this request.
            if ($config['driver'] !== 'database' || ($config['connection'] ?? '') !== '') {
                return;
            }

            $container = $this->manager->getContainer();
            $connection = $container->make(ConnectionScope::class)->override();

            if ($connection === null || $connection === $container->make('config')->string('database.default')) {
                return;
            }
        }

        if ($this->configHitsLottery($config)) {
            $session->getHandler()->gc($this->getSessionLifetimeInSeconds());
        }
    }

    /**
     * Determine if the configuration odds hit the lottery.
     *
     * @param array<string, mixed> $config
     */
    protected function configHitsLottery(array $config): bool
    {
        return random_int(1, $config['lottery'][1]) <= $config['lottery'][0];
    }

    /**
     * Store the current URL for the request if necessary.
     */
    protected function storeCurrentUrl(Request $request, Session $session): void
    {
        if ($request->isMethod('GET')
            && ($route = $request->route()) instanceof Route
            && ! $request->ajax()
            && ! $request->prefetch()
            && ! $request->isPrecognitive()
            && ! $session->isReadOnly()) {
            $session->setPreviousUrl($request->fullUrl());
            $session->setPreviousRoute($route->getName());
        }
    }

    /**
     * Add the session cookie to the application response.
     */
    protected function addCookieToResponse(Request $request, Response $response, Session $session): void
    {
        // The ID of a read-only session is never saved, so the browser keeps its current cookie.
        if (! $session->isReadOnly() && $this->sessionIsPersistent($config = $this->manager->getSessionConfig())) {
            $cookieConfig = static::resolveCookieConfig($request, $config);

            $response->headers->setCookie(new Cookie(
                $session->getName(),
                $session->getId(),
                $this->getCookieExpirationDate(),
                $cookieConfig['path'],
                $cookieConfig['domain'],
                $cookieConfig['secure'],
                $cookieConfig['http_only'],
                false,
                $cookieConfig['same_site'],
                $cookieConfig['partitioned']
            ));
        }
    }

    /**
     * Get the session cookie configuration.
     *
     * @param array<string, mixed> $config
     * @return SessionCookieConfig
     */
    public static function resolveCookieConfig(Request $request, array $config): array
    {
        $cookieConfig = [
            'path' => $config['path'],
            'domain' => $config['domain'],
            'secure' => $config['secure'],
            'http_only' => $config['http_only'],
            'same_site' => $config['same_site'],
            'partitioned' => $config['partitioned'],
        ];

        foreach (static::$sessionCookieCallbacks as $callback) {
            $cookieConfig = $callback($request, $cookieConfig);
        }

        return $cookieConfig;
    }

    /**
     * Register a callback to configure the session cookie attributes.
     *
     * The callback persists in a static property for the worker lifetime and
     * runs on every session cookie write across all coroutines. Callbacks run
     * in registration order; later callbacks receive the values returned by
     * earlier callbacks and may overwrite them.
     *
     * @param Closure(Request, SessionCookieConfig): SessionCookieConfig $callback
     */
    #[BootOnly]
    public static function configureSessionCookieUsing(Closure $callback): void
    {
        static::$sessionCookieCallbacks[] = $callback;
    }

    /**
     * Save the session data to storage.
     */
    protected function saveSession(Request $request): void
    {
        if (! $request->isPrecognitive()) {
            ($request->hasSession() ? $request->session() : $this->manager->driver())->save();
        }
    }

    /**
     * Preserve the original failure unless the save was canceled.
     */
    private function saveSessionAfterFailure(Request $request): void
    {
        try {
            $this->saveSession($request);
        } catch (Throwable $failure) {
            if (Coroutine::causedByCancellation($failure)) {
                throw $failure;
            }
        }
    }

    /**
     * Get the session lifetime in seconds.
     */
    protected function getSessionLifetimeInSeconds(): int
    {
        return $this->manager->getSessionConfig()['lifetime'] * 60;
    }

    /**
     * Get the cookie expiration date.
     */
    protected function getCookieExpirationDate(): DateTimeInterface|int
    {
        if ($this->manager->getSessionConfig()['expire_on_close']) {
            return 0;
        }

        $now = CarbonImmutable::hasTestNow() ? CarbonImmutable::now()->getTimestamp() : time();

        return $now + $this->getSessionLifetimeInSeconds();
    }

    /**
     * Determine if a session driver has been configured.
     */
    protected function sessionConfigured(): bool
    {
        return ! is_null($this->manager->getSessionConfig()['driver']);
    }

    /**
     * Determine if the configured session driver is persistent.
     *
     * @param null|array<string, mixed> $config
     */
    protected function sessionIsPersistent(?array $config = null): bool
    {
        $config ??= $this->manager->getSessionConfig();

        return ! is_null($config['driver']);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$sessionCookieCallbacks = [];
    }
}
