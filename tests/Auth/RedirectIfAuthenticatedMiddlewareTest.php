<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth;

use Hypervel\Auth\AuthenticationRedirects;
use Hypervel\Auth\AuthManager;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Auth\Middleware\RedirectIfAuthenticated;
use Hypervel\Auth\RequestGuard;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\URL;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Symfony\Component\HttpFoundation\Response;

class RedirectIfAuthenticatedMiddlewareTest extends TestCase
{
    use VerifiesDoubles;

    protected function setUp(): void
    {
        parent::setUp();

        RedirectIfAuthenticated::flushState();
    }

    public function testItCanGenerateDefinitionViaStaticMethod(): void
    {
        $signature = RedirectIfAuthenticated::using('foo');
        $this->assertSame('Hypervel\Auth\Middleware\RedirectIfAuthenticated:foo', $signature);

        $signature = RedirectIfAuthenticated::using('foo', 'bar');
        $this->assertSame('Hypervel\Auth\Middleware\RedirectIfAuthenticated:foo,bar', $signature);

        $signature = RedirectIfAuthenticated::using('foo', 'bar', 'baz');
        $this->assertSame('Hypervel\Auth\Middleware\RedirectIfAuthenticated:foo,bar,baz', $signature);
    }

    public function testPassesThroughWhenGuest(): void
    {
        $this->swapAuthGuard(authenticated: false);

        $request = Request::create('/login', 'GET');
        $response = new Response('ok');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => $response);

        $this->assertSame($response, $result);
    }

    public function testRedirectsWhenAuthenticated(): void
    {
        $this->swapAuthGuard(authenticated: true);

        $request = Request::create('/login', 'GET');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => new Response('should not reach'));

        $this->assertSame(302, $result->getStatusCode());
    }

    public function testCustomRedirectCallbackIsUsed(): void
    {
        $this->swapAuthGuard(authenticated: true);

        RedirectIfAuthenticated::redirectUsing(fn (Request $request) => '/custom-path');
        AuthenticationRedirects::redirectUsersTo('/shared');

        $request = Request::create('/login', 'GET');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => new Response('should not reach'));

        $this->assertSame(302, $result->getStatusCode());
        $this->assertStringContainsString('/custom-path', $result->headers->get('Location'));
    }

    public function testDefaultRedirectFallsBackToSlash(): void
    {
        $this->swapAuthGuard(authenticated: true);

        $request = Request::create('/login', 'GET');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => new Response('should not reach'));

        $this->assertSame(302, $result->getStatusCode());
        $this->assertSame(url('/'), $result->getTargetUrl());
    }

    public function testSignedInDestinationPrefersRoutableNamesThenRegisteredGetPaths(): void
    {
        $request = Request::create('/login');
        Route::get('home', fn () => 'home');
        Route::get('dashboard', fn () => 'dashboard');
        Route::name('dashboard')->get('{tenant}/panel', fn () => 'panel');
        Route::compileAndWarm();

        $this->assertSame('/dashboard', AuthenticationRedirects::userDestination($request));

        Route::name('home')->get('welcome', fn () => 'welcome');
        $this->assertSame(url('/welcome'), AuthenticationRedirects::userDestination($request));

        URL::defaults(['tenant' => 'acme']);
        $this->assertSame(url('/acme/panel'), AuthenticationRedirects::userDestination($request));
    }

    public function testMultipleGuardsRedirectsIfAnyAuthenticated(): void
    {
        $guestGuard = Double::for(Guard::class)->strict();
        $guestGuard->allows('check')->returns(false);

        $authGuard = Double::for(Guard::class)->strict();
        $authGuard->allows('check')->returns(true);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->expects('guard')->with('web')->returns($guestGuard);
        $factory->expects('guard')->with('api')->returns($authGuard);
        Auth::swap($factory);

        $request = Request::create('/login', 'GET');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => new Response('should not reach'), 'web', 'api');

        $this->assertSame(302, $result->getStatusCode());
    }

    public function testPassesThroughWhenAllGuardsAreGuests(): void
    {
        $guard1 = Double::for(Guard::class)->strict();
        $guard1->allows('check')->returns(false);

        $guard2 = Double::for(Guard::class)->strict();
        $guard2->allows('check')->returns(false);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->expects('guard')->with('web')->returns($guard1);
        $factory->expects('guard')->with('api')->returns($guard2);
        $factory->expects('shouldUse')->with('web');
        Auth::swap($factory);

        $request = Request::create('/login', 'GET');
        $response = new Response('ok');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => $response, 'web', 'api');

        $this->assertSame($response, $result);
    }

    public function testNamedGuardIsSelectedOnPassThrough(): void
    {
        $auth = $this->makeAuthManager(webAuthenticated: false, secondaryAuthenticated: false);
        Auth::swap($auth);

        $request = Request::create('/login', 'GET');
        $response = new Response('ok');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => $response, 'secondary');

        $this->assertSame($response, $result);
        $this->assertSame('secondary', $auth->getDefaultDriver());
    }

    public function testFirstListedGuardIsSelectedForMultipleGuards(): void
    {
        $auth = $this->makeAuthManager(webAuthenticated: false, secondaryAuthenticated: false);
        Auth::swap($auth);

        $request = Request::create('/login', 'GET');
        $response = new Response('ok');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => $response, 'secondary', 'web');

        $this->assertSame($response, $result);
        $this->assertSame('secondary', $auth->getDefaultDriver());
    }

    public function testBareGuestSelectsNothing(): void
    {
        $auth = $this->makeAuthManager(webAuthenticated: false, secondaryAuthenticated: false);
        Auth::swap($auth);

        $request = Request::create('/login', 'GET');
        $response = new Response('ok');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => $response);

        $this->assertSame($response, $result);
        $this->assertFalse(CoroutineContext::has(AuthManager::DEFAULT_GUARD_CONTEXT_KEY));
    }

    public function testNoSelectionOnRedirect(): void
    {
        $auth = $this->makeAuthManager(webAuthenticated: false, secondaryAuthenticated: true);
        Auth::swap($auth);

        $request = Request::create('/login', 'GET');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => new Response('should not reach'), 'secondary');

        $this->assertSame(302, $result->getStatusCode());
        $this->assertFalse(CoroutineContext::has(AuthManager::DEFAULT_GUARD_CONTEXT_KEY));
    }

    public function testBareGuestMiddlewareUsesCurrentDefaultGuardSelectedByShouldUse(): void
    {
        $auth = $this->makeAuthManager(webAuthenticated: true, secondaryAuthenticated: false);
        Auth::swap($auth);
        $auth->shouldUse('secondary');

        $request = Request::create('/login', 'GET');
        $response = new Response('ok');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => $response);

        $this->assertSame($response, $result);
        $this->assertSame('secondary', $auth->getDefaultDriver());
    }

    public function testFlushStateClearsRedirectCallback(): void
    {
        RedirectIfAuthenticated::redirectUsing(fn () => '/custom');

        RedirectIfAuthenticated::flushState();

        // After flush, authenticated user should use default redirect (not custom)
        $this->swapAuthGuard(authenticated: true);

        $request = Request::create('/login', 'GET');

        $middleware = new RedirectIfAuthenticated;
        $result = $middleware->handle($request, fn () => new Response('should not reach'));

        $this->assertSame(302, $result->getStatusCode());
        $location = $result->headers->get('Location');
        $this->assertStringNotContainsString('/custom', $location);
    }

    /**
     * Swap the Auth facade with a mock guard.
     */
    protected function swapAuthGuard(bool $authenticated): void
    {
        $guard = Double::for(Guard::class)->strict();
        $guard->allows('check')->returns($authenticated);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->allows('guard')->returns($guard);
        Auth::swap($factory);
    }

    /**
     * Create an auth manager with web and secondary guards.
     */
    protected function makeAuthManager(bool $webAuthenticated, bool $secondaryAuthenticated): AuthManager
    {
        $container = new Container;
        $container->instance('config', new Repository([
            'auth' => [
                'defaults' => ['guard' => 'web'],
                'guards' => [
                    'web' => ['driver' => 'web'],
                    'secondary' => ['driver' => 'secondary'],
                ],
            ],
        ]));

        $auth = new AuthManager($container);

        $auth->extend('web', fn (): RequestGuard => new RequestGuard(
            'web',
            static fn (): ?Authenticatable => $webAuthenticated ? Double::for(Authenticatable::class)->strict() : null,
            $container,
            Double::for(EloquentUserProvider::class)->strict(),
        ));

        $auth->extend('secondary', fn (): RequestGuard => new RequestGuard(
            'secondary',
            static fn (): ?Authenticatable => $secondaryAuthenticated ? Double::for(Authenticatable::class)->strict() : null,
            $container,
            Double::for(EloquentUserProvider::class)->strict(),
        ));

        return $auth;
    }
}
