<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Hypervel\Auth\AuthenticationException;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Auth\SessionGuard;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Http\Request;
use Hypervel\Sanctum\Http\Middleware\AuthenticateSession;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Middleware\AuthenticateSession as SessionAuthenticateSession;
use Hypervel\Session\Store;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Sanctum\Fixtures\TestUser;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateSessionTest extends TestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'auth.guards.web' => [
                'driver' => 'session',
                'provider' => 'users',
                'passwords' => null,
                'password_timeout' => null,
                'remember' => null,
            ],
            'auth.guards.admin' => [
                'driver' => 'session',
                'provider' => 'users',
                'passwords' => null,
                'password_timeout' => null,
                'remember' => null,
            ],
            'auth.providers.users' => [
                'driver' => 'eloquent',
                'model' => TestUser::class,
                'cache' => [
                    'enabled' => false,
                    'store' => null,
                    'ttl' => 300,
                    'prefix' => EloquentUserProvider::DEFAULT_CACHE_PREFIX,
                    'tags' => null,
                ],
            ],
        ]);
    }

    public function testUnionOfSanctumGuardsSessionGuardsIsChecked(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.guards.sanctum', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => ['primary' => 'web'],
            'passwords' => null,
            'password_timeout' => null,
        ]);
        $config->set('auth.guards.admin-api', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => ['primary' => 'admin'],
            'passwords' => null,
            'password_timeout' => null,
        ]);

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('new-password'));
        $auth->guard('admin')->setUser($this->user('new-password'));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', $this->passwordHash('web', 'old-password'));
        $request->session()->put('password_hash_admin', $this->passwordHash('admin', 'old-password'));

        try {
            $this->middleware()->handle($request, fn () => new Response('next'));
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Unauthenticated.', $exception->getMessage());
            $this->assertSame(['web', 'admin', 'sanctum'], $exception->guards());
            $this->assertFalse($request->session()->has('password_hash_web'));
            $this->assertFalse($request->session()->has('password_hash_admin'));
        }
    }

    public function testNumericGuardNameIsPreservedWhenStoringAndCheckingTheHash(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.guards.0', $config->array('auth.guards.web'));
        $config->set('auth.guards.sanctum.session_guards', ['0']);

        $guard = $this->app->make('auth')->guard('0');
        $guard->setUser($this->user('original'));
        $request = $this->requestWithSession();
        $next = fn () => new Response('next');

        $this->middleware()->handle($request, $next);
        $this->assertSame($this->passwordHash('0', 'original'), $request->session()->get('password_hash_0'));

        $guard->setUser($this->user('changed'));

        try {
            $this->middleware()->handle($request, $next);
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame(['0', 'sanctum'], $exception->guards());
        }
    }

    public function testPasswordHashesAreComparedAgainstEachGuardsOwnUser(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('web-password'));
        $auth->guard('admin')->setUser($this->user('admin-password'));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', $this->passwordHash('web', 'web-password'));
        $request->session()->put('password_hash_admin', $this->passwordHash('admin', 'admin-password'));

        $response = $this->middleware()->handle($request, fn () => new Response('next'));

        $this->assertSame('next', $response->getContent());
        $this->assertSame($this->passwordHash('web', 'web-password'), $request->session()->get('password_hash_web'));
        $this->assertSame($this->passwordHash('admin', 'admin-password'), $request->session()->get('password_hash_admin'));
    }

    public function testOnlyGuardWithStalePasswordHashIsReportedBeforeSessionFlush(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('web-password'));
        $auth->guard('admin')->setUser($this->user('new-admin-password'));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', $this->passwordHash('web', 'web-password'));
        $request->session()->put('password_hash_admin', $this->passwordHash('admin', 'old-admin-password'));

        try {
            $this->middleware()->handle($request, fn () => new Response('next'));
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Unauthenticated.', $exception->getMessage());
            $this->assertSame(['admin', 'sanctum'], $exception->guards());
            $this->assertFalse($request->session()->has('password_hash_web'));
            $this->assertFalse($request->session()->has('password_hash_admin'));
        }
    }

    public function testAuthenticatedSessionGuardsStorePasswordHashesAfterRequest(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('web-password'));
        $auth->guard('admin')->setUser($this->user('admin-password'));

        $request = $this->requestWithSession();

        $response = $this->middleware()->handle($request, fn () => new Response('next'));

        $this->assertSame('next', $response->getContent());
        $this->assertSame($this->passwordHash('web', 'web-password'), $request->session()->get('password_hash_web'));
        $this->assertSame($this->passwordHash('admin', 'admin-password'), $request->session()->get('password_hash_admin'));
    }

    public function testUserWithoutPasswordKeepsMatchingPasswordHash(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user(null));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', $this->passwordHash('web', null));

        $response = $this->middleware()->handle($request, fn (): Response => new Response('next'));

        $this->assertSame('next', $response->getContent());
        $this->assertSame($this->passwordHash('web', null), $request->session()->get('password_hash_web'));
    }

    public function testRawPasswordHashIsRejected(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('web-password'));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', 'web-password');

        try {
            $this->middleware()->handle($request, fn () => new Response('next'));
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Unauthenticated.', $exception->getMessage());
            $this->assertSame(['web', 'sanctum'], $exception->guards());
            $this->assertFalse($request->session()->has('password_hash_web'));
        }
    }

    public function testMalformedPasswordHashIsRejected(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('web-password'));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', ['not-a-password-hash']);

        try {
            $this->middleware()->handle($request, fn () => new Response('next'));
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Unauthenticated.', $exception->getMessage());
            $this->assertSame(['web', 'sanctum'], $exception->guards());
            $this->assertFalse($request->session()->has('password_hash_web'));
        }
    }

    public function testValidRememberCookieHashIsAccepted(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $guard = $this->rememberedGuard('web', 'web-password');

        $request = $this->requestWithSession([
            $guard->getRecallerName() => '1|token|' . $this->passwordHash('web', 'web-password'),
        ]);

        $response = $this->middleware()->handle($request, fn () => new Response('next'));

        $this->assertSame('next', $response->getContent());
        $this->assertSame($this->passwordHash('web', 'web-password'), $request->session()->get('password_hash_web'));
    }

    public function testStaleRememberCookieHashIsRejected(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $guard = $this->rememberedGuard('web', 'new-web-password');

        $request = $this->requestWithSession([
            $guard->getRecallerName() => '1|token|' . $this->passwordHash('web', 'old-web-password'),
        ]);

        try {
            $this->middleware()->handle($request, fn () => new Response('next'));
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Unauthenticated.', $exception->getMessage());
            $this->assertSame(['web', 'sanctum'], $exception->guards());
            $this->assertFalse($request->session()->has('password_hash_web'));
        }
    }

    public function testMissingRememberCookieHashIsRejected(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $guard = $this->rememberedGuard('web', 'web-password');

        $request = $this->requestWithSession([
            $guard->getRecallerName() => '1|token',
        ]);

        try {
            $this->middleware()->handle($request, fn () => new Response('next'));
            $this->fail('Expected authentication exception was not thrown.');
        } catch (AuthenticationException $exception) {
            $this->assertSame('Unauthenticated.', $exception->getMessage());
            $this->assertSame(['web', 'sanctum'], $exception->guards());
            $this->assertFalse($request->session()->has('password_hash_web'));
        }
    }

    public function testSessionAuthenticateSessionHashIsAcceptedBySanctum(): void
    {
        $this->configureWebAndAdminSanctumGuards();

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($user = $this->user('web-password'));

        $request = $this->requestWithSession();
        $request->setUserResolver(fn () => $user);

        $sessionMiddleware = new SessionAuthenticateSession($auth);
        $sessionMiddleware->handle($request, fn () => new Response('session'));

        $this->assertSame($this->passwordHash('web', 'web-password'), $request->session()->get('password_hash_web'));

        $response = $this->middleware()->handle($request, fn () => new Response('sanctum'));

        $this->assertSame('sanctum', $response->getContent());
        $this->assertSame($this->passwordHash('web', 'web-password'), $request->session()->get('password_hash_web'));
    }

    public function testSanctumEntryWithoutSessionGuardsContributesNothing(): void
    {
        $this->app->make('config')->set('auth.guards.sanctum', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'passwords' => null,
            'password_timeout' => null,
        ]);
        $this->app->make('auth')->forgetGuards();

        $request = $this->requestWithSession();

        $response = $this->middleware()->handle($request, fn () => new Response('next'));

        $this->assertSame('next', $response->getContent());
    }

    public function testMalformedSessionGuardsEntriesAreSkippedByUnion(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.guards.bad-api', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => 'web',
            'passwords' => null,
            'password_timeout' => null,
        ]);
        $config->set('auth.guards.sanctum', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => [123, '', 'admin'],
            'passwords' => null,
            'password_timeout' => null,
        ]);

        $auth = $this->app->make('auth');
        $auth->forgetGuards();
        $auth->guard('web')->setUser($this->user('web-password'));
        $auth->guard('admin')->setUser($this->user('admin-password'));

        $request = $this->requestWithSession();
        $request->session()->put('password_hash_web', 'stale-web-password');
        $request->session()->put('password_hash_admin', $this->passwordHash('admin', 'admin-password'));

        $response = $this->middleware()->handle($request, fn () => new Response('next'));

        $this->assertSame('next', $response->getContent());
        $this->assertSame('stale-web-password', $request->session()->get('password_hash_web'));
        $this->assertSame($this->passwordHash('admin', 'admin-password'), $request->session()->get('password_hash_admin'));
    }

    private function middleware(): AuthenticateSession
    {
        return $this->app->make(AuthenticateSession::class);
    }

    private function configureWebAndAdminSanctumGuards(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.guards.sanctum', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => ['web'],
            'passwords' => null,
            'password_timeout' => null,
        ]);
        $config->set('auth.guards.admin-api', [
            'driver' => 'sanctum',
            'provider' => 'users',
            'session_guards' => ['admin'],
            'passwords' => null,
            'password_timeout' => null,
        ]);
    }

    private function requestWithSession(array $cookies = []): Request
    {
        $request = new Request(cookies: $cookies);
        $request->setHypervelSession(new Store('name', new ArraySessionHandler(1)));

        return $request;
    }

    private function rememberedGuard(string $guard, string $password): SessionGuard
    {
        $auth = $this->app->make('auth');
        $auth->forgetGuards();

        /** @var SessionGuard $guardInstance */
        $guardInstance = $auth->guard($guard);
        $guardInstance->setUser($this->user($password));

        (function (): void {
            $this->setContextState('viaRemember', true);
        })->call($guardInstance);

        return $guardInstance;
    }

    private function passwordHash(string $guard, ?string $password): string
    {
        return $this->app->make('auth')->guard($guard)->hashPasswordForCookie($password);
    }

    private function user(?string $password): AuthenticatableContract
    {
        return new class($password) implements AuthenticatableContract {
            public function __construct(
                private readonly ?string $password,
            ) {
            }

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): int
            {
                return 1;
            }

            public function getAuthPasswordName(): string
            {
                return 'password';
            }

            public function getAuthPassword(): ?string
            {
                return $this->password;
            }

            public function getRememberToken(): ?string
            {
                return null;
            }

            /**
             * Set the remember token.
             */
            public function setRememberToken(?string $value): void
            {
            }

            public function getRememberTokenName(): string
            {
                return 'remember_token';
            }
        };
    }
}
