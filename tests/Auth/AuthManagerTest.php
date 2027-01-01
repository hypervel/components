<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth;

use Closure;
use ErrorException;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Auth\AuthManager;
use Hypervel\Auth\DatabaseUserProvider;
use Hypervel\Auth\EloquentUserProvider;
use Hypervel\Auth\Middleware\Authenticate;
use Hypervel\Auth\Middleware\RedirectIfAuthenticated;
use Hypervel\Auth\RequestGuard;
use Hypervel\Auth\SessionGuard;
use Hypervel\Auth\TokenGuard;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\ModelCacheCoordinator;
use Hypervel\Cache\ModelCacheStoreValidator;
use Hypervel\Cache\RedisStore;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Hashing\Hasher as HashContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Query\Builder;
use Hypervel\Foundation\Auth\User as FoundationUser;
use Hypervel\Http\Request;
use Hypervel\Support\Facades\Auth as AuthFacade;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

use function Hypervel\Coroutine\parallel;
use function usleep;

class AuthManagerTest extends TestCase
{
    use InteractsWithExceptionTraces;
    use VerifiesDoubles;

    public function testGetDefaultDriverFromConfig(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');

        $this->assertSame('foo', $manager->getDefaultDriver());
    }

    public function testGetDefaultDriverFromContext(): void
    {
        $manager = new AuthManager($this->getContainer());

        CoroutineContext::set(AuthManager::DEFAULT_GUARD_CONTEXT_KEY, 'foo');

        Coroutine::create(function () use ($manager) {
            CoroutineContext::set(AuthManager::DEFAULT_GUARD_CONTEXT_KEY, 'bar');

            $this->assertSame('bar', $manager->getDefaultDriver());
        });

        $this->assertSame('foo', $manager->getDefaultDriver());
    }

    public function testGetDefaultDriverAcceptsFalseyContextValue(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');

        CoroutineContext::set(AuthManager::DEFAULT_GUARD_CONTEXT_KEY, '0');

        $this->assertSame('0', $manager->getDefaultDriver());
    }

    public function testSetDefaultDriverUsesContext(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->setDefaultDriver('api');

        $this->assertSame('api', $manager->getDefaultDriver());
        $this->assertSame('api', CoroutineContext::get(AuthManager::DEFAULT_GUARD_CONTEXT_KEY));
    }

    public function testShouldUseSetsDefaultDriverAndUserResolver(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'web');
        $container->make('config')
            ->set('auth.guards.api', ['driver' => 'custom']);

        $guard = Double::for(Guard::class)->strict();
        $manager->extend('custom', function () use ($guard) {
            return $guard;
        });

        $manager->shouldUse('api');

        $this->assertSame('api', $manager->getDefaultDriver());
        // The user resolver should have been updated
        $this->assertInstanceOf(Closure::class, $manager->userResolver());
    }

    public function testShouldUseAcceptsFalseyGuardName(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');

        $manager->shouldUse('0');

        $this->assertSame('0', $manager->getDefaultDriver());
    }

    public function testShouldUseWithEmptyNameUsesDefaultDriver(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');

        $manager->shouldUse('');

        $this->assertSame('foo', $manager->getDefaultDriver());
    }

    public function testExtendDriver(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);
        $guard = Double::for(Guard::class)->strict();

        $manager->extend('bar', function () use ($guard) {
            return $guard;
        });

        $this->assertSame($guard, $manager->guard('foo'));
    }

    public function testDottedGuardAndProviderNamesSelectLiteralRecords(): void
    {
        $manager = new AuthManager($this->getContainer([
            'guards' => [
                'portal' => ['admin' => ['driver' => 'token', 'provider' => 'wrong']],
                'portal.admin' => ['driver' => 'token', 'provider' => 'staff.users'],
            ],
            'providers' => [
                'staff' => ['users' => ['driver' => 'wrong']],
                'staff.users' => ['driver' => 'custom'],
            ],
        ]));
        $provider = Double::for(UserProvider::class)->strict();
        $manager->provider('custom', static fn () => $provider);

        $this->assertSame('staff.users', $manager->getUserProviderName('portal.admin'));
        $guard = $manager->guard('portal.admin');
        $this->assertInstanceOf(TokenGuard::class, $guard);
        $this->assertSame($provider, $guard->getProvider());
    }

    public function testGuardWithExplicitFalseyNameDoesNotFallBackToDefaultDriver(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');
        $container->make('config')
            ->set('auth.guards.0', ['driver' => 'bar']);
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $guard = Double::for(Guard::class)->strict();
        $test = $this;
        $manager->extend('bar', function ($app, string $name) use ($guard, $test): Guard {
            $test->assertSame('0', $name);

            return $guard;
        });

        $this->assertSame($guard, $manager->guard('0'));
    }

    public function testGuardWithEmptyNameUsesDefaultDriver(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $guard = Double::for(Guard::class)->strict();
        $manager->extend('bar', fn () => $guard);

        $this->assertSame($guard, $manager->guard(''));
        $this->assertSame($manager->guard(), $manager->guard(''));
    }

    public function testForwardedGuardCallsHideCredentialsFromExceptionTraces(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->expects('getDefaultConnection')->returns('default');
        $resolver->expects('connection')->resolves(fn () => throw new RuntimeException('Database is unavailable.'));
        $provider = new DatabaseUserProvider($resolver, Double::for(HashContract::class)->strict(), 'users');
        $manager->extend('bar', fn () => new TokenGuard('foo', $provider, $container));

        $this->assertTraceArgumentsHide(
            'secret-token',
            fn () => $manager->validate(['api_token' => 'secret-token']),
        );
    }

    public function testExtendCallbackIsBoundToManager(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $boundTo = null;
        $manager->extend('bar', function () use (&$boundTo) {
            $boundTo = $this;

            return Double::for(Guard::class)->strict();
        });

        $manager->guard('foo');

        $this->assertSame($manager, $boundTo);
    }

    public function testCreateUserProviderReturnsNullWhenNoProviderIsConfigured(): void
    {
        $manager = new AuthManager($this->getContainer());

        $this->assertNull($manager->createUserProvider());
    }

    public function testGetDefaultUserProviderUsesCurrentDefaultGuard(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $config = $container->make('config');
        $config->set('auth.defaults.guard', 'web');
        $config->set('auth.guards.web.provider', 'users');
        $config->set('auth.guards.admin.provider', 'admins');

        $this->assertSame('users', $manager->getDefaultUserProvider());

        $manager->shouldUse('admin');

        $this->assertSame('admins', $manager->getDefaultUserProvider());
    }

    public function testGetUserProviderNameUsesSelectedOrExplicitGuardWithoutChangingSelection(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $config = $container->make('config');
        $config->set('auth.defaults.guard', 'web');
        $config->set('auth.guards.web.provider', 'users');
        $config->set('auth.guards.admin.provider', 'admins');

        $manager->shouldUse('admin');

        $this->assertSame('admins', $manager->getUserProviderName());
        $this->assertSame('admins', $manager->getUserProviderName(''));
        $this->assertSame('users', $manager->getUserProviderName('web'));
        $this->assertSame('admins', $manager->getUserProviderName(AuthManagerGuardEnum::Admin));
        $this->assertSame('admin', $manager->getDefaultDriver());
    }

    public function testGetUserProviderNameIsIsolatedBetweenConcurrentCoroutines(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $config = $container->make('config');
        $config->set('auth.defaults.guard', 'web');
        $config->set('auth.guards.web.provider', 'users');
        $config->set('auth.guards.admin.provider', 'admins');

        [$users, $admins] = parallel([
            function () use ($manager): ?string {
                $manager->shouldUse('web');
                usleep(5000);

                return $manager->getUserProviderName();
            },
            function () use ($manager): ?string {
                $manager->shouldUse('admin');
                usleep(5000);

                return $manager->getUserProviderName();
            },
        ]);

        $this->assertSame('users', $users);
        $this->assertSame('admins', $admins);
    }

    public function testGetDefaultUserProviderReturnsNullWhenCurrentGuardHasNoProvider(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')->set('auth.defaults.guard', 'api');
        $container->make('config')->set('auth.guards.api', ['driver' => 'token']);

        $this->assertNull($manager->getDefaultUserProvider());
    }

    public function testUserProviderNamesNormalizeAnEmptyProviderToNull(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')->set('auth.defaults.guard', 'api');
        $container->make('config')->set('auth.guards.api.provider', '');

        $this->assertNull($manager->getUserProviderName());
        $this->assertNull($manager->getDefaultUserProvider());
    }

    public function testCreateNullUserProvider(): void
    {
        $manager = new AuthManager($this->getContainer());

        $this->assertNull($manager->createUserProvider('foo'));
    }

    #[DataProvider('guardCreatorProvider')]
    public function testBuiltInGuardCreatorsRequireProvider(string $method): void
    {
        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIsOrContains('Undefined array key "provider"');

        (new AuthManager($this->app))->{$method}('api', []);
    }

    #[DataProvider('guardCreatorProvider')]
    public function testBuiltInGuardCreatorsRejectAnUndefinedProvider(string $method): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('Authentication user provider [missing] is not defined.'));

        (new AuthManager($this->app))->{$method}('api', ['provider' => 'missing']);
    }

    /**
     * Provide built-in guard creator methods.
     */
    public static function guardCreatorProvider(): array
    {
        return [
            'session' => ['createSessionDriver'],
            'token' => ['createTokenDriver'],
        ];
    }

    #[DataProvider('defaultRememberConfigurationProvider')]
    public function testSessionCreatorKeepsBuiltInRememberDurationWhenNotConfigured(array $config): void
    {
        $guard = (new AuthManager($this->app))->createSessionDriver('web', $config);
        $rememberDuration = new ReflectionProperty(SessionGuard::class, 'rememberDuration');

        $this->assertSame(576000, $rememberDuration->getValue($guard));
    }

    /**
     * Provide configurations that keep the built-in remember duration.
     */
    public static function defaultRememberConfigurationProvider(): array
    {
        return [
            'omitted' => [['provider' => 'users']],
            'explicit null' => [['provider' => 'users', 'remember' => null]],
        ];
    }

    public function testSessionCreatorUsesConfiguredRememberDuration(): void
    {
        $guard = (new AuthManager($this->app))->createSessionDriver('web', [
            'provider' => 'users',
            'remember' => 120,
        ]);
        $rememberDuration = new ReflectionProperty(SessionGuard::class, 'rememberDuration');

        $this->assertSame(120, $rememberDuration->getValue($guard));
    }

    public function testTokenCreatorKeepsConstructorOwnedDefaultsForPartialRecord(): void
    {
        $guard = (new AuthManager($this->app))->createTokenDriver('api', [
            'provider' => 'users',
        ]);

        $this->assertSame('api_token', (new ReflectionProperty(TokenGuard::class, 'inputKey'))->getValue($guard));
        $this->assertSame('api_token', (new ReflectionProperty(TokenGuard::class, 'storageKey'))->getValue($guard));
        $this->assertFalse((new ReflectionProperty(TokenGuard::class, 'hash'))->getValue($guard));
    }

    public function testCreateDatabaseUserProvider(): void
    {
        $manager = new AuthManager($container = $this->getContainer());

        $container->make('config')
            ->set('auth.providers.foo', [
                'driver' => 'database',
                'connection' => 'foo',
                'table' => 'users',
            ]);

        $query = Double::for(Builder::class)->strict();
        $query->expects('useWritePdo');
        $query->expects('find')->with(1)->returns(null);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('table')->with('users')->returns($query);
        $resolutions = 0;
        $database = Double::for(ConnectionResolverInterface::class)->strict();
        $database->expects('connection')
            ->with('foo')
            ->resolves(function () use (&$resolutions, $connection) {
                ++$resolutions;

                return $connection;
            });

        $container->instance('db', $database);
        $container->instance('hash', Double::for(HashContract::class)->strict());

        $provider = $manager->createUserProvider('foo');

        $this->assertInstanceOf(DatabaseUserProvider::class, $provider);
        $this->assertSame(0, $resolutions);
        $this->assertNull($provider->retrieveById(1));
        $this->assertSame(1, $resolutions);
    }

    public function testDatabaseUserProviderUsesDefaultConnectionWhenOmitted(): void
    {
        $this->app->make('config')->set('auth.providers.database', [
            'driver' => 'database',
            'table' => 'users',
        ]);
        $query = Double::for(Builder::class)->strict();
        $query->expects('useWritePdo');
        $query->expects('find')->with(1)->returns(null);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('table')->with('users')->returns($query);
        $database = Double::for(ConnectionResolverInterface::class)->strict();
        $database->expects('getDefaultConnection')->returns('default');
        $database->expects('connection')
            ->with('default')
            ->returns($connection);
        $this->app->instance('db', $database);

        $provider = (new AuthManager($this->app))->createUserProvider('database');

        $this->assertInstanceOf(DatabaseUserProvider::class, $provider);
        $this->assertNull($provider->retrieveById(1));
    }

    public function testDatabaseUserProviderRequiresDeclaredTable(): void
    {
        $this->app->make('config')->set('auth.providers.incomplete', [
            'driver' => 'database',
        ]);
        $database = Double::for(ConnectionResolverInterface::class)->strict();
        $database->expects('connection')->never();
        $this->app->instance('db', $database);

        $this->expectException(ErrorException::class);
        $this->expectExceptionMessageIsOrContains('Undefined array key "table"');

        (new AuthManager($this->app))->createUserProvider('incomplete');
    }

    public function testCreateCustomUserProvider(): void
    {
        $manager = new AuthManager($container = $this->getContainer());

        $container->make('config')
            ->set('auth.providers.foo', [
                'driver' => 'bar',
            ]);

        $provider = Double::for(UserProvider::class)->strict();
        $manager->provider('bar', fn () => $provider);

        $this->assertSame($provider, $manager->createUserProvider('foo'));
    }

    public function testMissingUserProviderDriverRetainsPurposeBuiltError(): void
    {
        $this->app->make('config')->set('auth.providers.undefined', []);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Authentication user provider [] is not defined.');

        (new AuthManager($this->app))->createUserProvider('undefined');
    }

    public function testShippedEloquentUserProviderResolvesWithCacheDisabled(): void
    {
        $provider = (new AuthManager($this->app))->createUserProvider('users');

        $this->assertInstanceOf(EloquentUserProvider::class, $provider);
        $this->assertFalse($provider->isCacheEnabled());
    }

    #[DataProvider('optionalEloquentProviderCacheProvider')]
    public function testEloquentUserProviderCacheMayBeOmittedOrNull(array $providerConfig): void
    {
        $this->app->make('config')->set('auth.providers.uncached', $providerConfig);

        $provider = (new AuthManager($this->app))->createUserProvider('uncached');

        $this->assertInstanceOf(EloquentUserProvider::class, $provider);
        $this->assertFalse($provider->isCacheEnabled());
    }

    /**
     * Provide Eloquent user provider records without cache configuration.
     */
    public static function optionalEloquentProviderCacheProvider(): iterable
    {
        yield 'omitted' => [[
            'driver' => 'eloquent',
            'model' => AuthManagerCacheUserStub::class,
        ]];

        yield 'null' => [[
            'driver' => 'eloquent',
            'model' => AuthManagerCacheUserStub::class,
            'cache' => null,
        ]];

        yield 'flag omitted' => [[
            'driver' => 'eloquent',
            'model' => AuthManagerCacheUserStub::class,
            'cache' => ['store' => 'unused'],
        ]];
    }

    public function testCreatingAProviderRejectsAStringCacheFlag(): void
    {
        config(['auth.providers.users.cache.enabled' => 'false']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('cache.enabled');

        (new AuthManager($this->app))->createUserProvider('users');
    }

    public function testPartialEloquentUserProviderCacheUsesProviderDefaults(): void
    {
        $this->app->make('config')->set('auth.providers.cached', [
            'driver' => 'eloquent',
            'model' => AuthManagerCacheUserStub::class,
            'cache' => [
                'enabled' => true,
            ],
        ]);
        $repository = Double::for(CacheRepository::class)->strict();
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('store')->with(null)->returns($repository);
        $this->app->instance('cache', $cache);
        $validator = Double::for(ModelCacheStoreValidator::class)->strict();
        $validator->expects('validate')
            ->with(Argument::same($repository), 'Auth user cache for model [' . AuthManagerCacheUserStub::class . ']');
        $this->app->instance(ModelCacheStoreValidator::class, $validator);

        $provider = (new AuthManager($this->app))->createUserProvider('cached');

        $this->assertInstanceOf(EloquentUserProvider::class, $provider);
        $this->assertTrue($provider->isCacheEnabled());
        $this->assertSame(
            EloquentUserProvider::DEFAULT_CACHE_TTL,
            (new ReflectionProperty($provider, 'cacheTtl'))->getValue($provider),
        );
        $this->assertSame(
            EloquentUserProvider::DEFAULT_CACHE_PREFIX,
            (new ReflectionProperty($provider, 'cachePrefix'))->getValue($provider),
        );
        $this->assertNull((new ReflectionProperty($provider, 'resolveCacheTags'))->getValue($provider));
    }

    #[DataProvider('invalidCacheTtlProvider')]
    public function testCreateEloquentUserProviderRejectsInvalidCacheTtl(mixed $ttl): void
    {
        $manager = new AuthManager($container = $this->getContainer([
            'providers' => [
                'users' => [
                    'driver' => 'eloquent',
                    'model' => AuthManagerCacheUserStub::class,
                    'cache' => [
                        'enabled' => true,
                        'ttl' => $ttl,
                    ],
                ],
            ],
        ]));

        Container::setInstance($container);
        $container->instance('hash', Double::for(HashContract::class)->strict());

        $cacheManager = Double::for(CacheManager::class)->strict();
        $cacheManager->expects('store')->never();
        $container->instance('cache', $cacheManager);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Authentication provider cache TTL must be a positive integer.');

        $manager->createUserProvider('users');
    }

    public static function invalidCacheTtlProvider(): iterable
    {
        yield 'null' => [null];
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'string' => ['300'];
    }

    public function testGetUserResolverIsolatedPerCoroutine(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->resolveUsersUsing(fn () => 'foo');

        Coroutine::create(function () use ($manager) {
            $manager->resolveUsersUsing(fn () => 'bar');

            $this->assertSame('bar', $manager->userResolver()());
        });

        $this->assertSame('foo', $manager->userResolver()());
    }

    public function testViaRequest(): void
    {
        $manager = new AuthManager($this->app);
        RequestContext::set(Request::create('/'));

        $this->app->make('config')
            ->set('auth.providers.foo', [
                'driver' => 'foo',
            ]);
        $this->app->make('config')
            ->set('auth.guards.foo', [
                'driver' => 'custom',
                'provider' => 'foo',
            ]);

        $provider = Double::for(UserProvider::class)->strict();
        $manager->provider('foo', fn () => $provider);

        $user = Double::for(Authenticatable::class)->strict();
        $manager->viaRequest('custom', function (Request $request, ?UserProvider $requestProvider) use ($provider, $user) {
            $this->assertSame($provider, $requestProvider);

            return $user;
        });

        $this->assertInstanceOf(RequestGuard::class, $guard = $manager->guard('foo'));
        $this->assertSame($provider, $guard->getProvider());
        $this->assertSame($user, $guard->user());
    }

    public function testViaRequestGuardWithoutProviderKeyGetsNullProvider(): void
    {
        $manager = new AuthManager($this->app);
        RequestContext::set(Request::create('/'));

        $this->app->make('config')
            ->set('auth.guards.foo', [
                'driver' => 'custom',
            ]);

        $user = Double::for(Authenticatable::class)->strict();
        $manager->viaRequest('custom', function (Request $request, ?UserProvider $requestProvider) use ($user) {
            $this->assertNull($requestProvider);

            return $user;
        });

        $this->assertInstanceOf(RequestGuard::class, $guard = $manager->guard('foo'));
        $this->assertNull($guard->getProvider());
        $this->assertSame($user, $guard->user());
    }

    public function testRedirectGuestsToSetsTheAuthMiddlewareDestination(): void
    {
        $manager = new AuthManager($this->getContainer());

        $guard = Double::for(Guard::class)->strict();
        $guard->allows('check')->returns(false);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->allows('guard')->with(null)->returns($guard);

        $manager->redirectGuestsTo('/login');

        try {
            (new Authenticate($factory))->handle(Request::create('/secret'), fn () => null);
        } catch (AuthenticationException $exception) {
            $this->assertSame('/login', $exception->redirectTo(Request::create('/secret')));

            return;
        }

        $this->fail('AuthenticationException was not thrown.');
    }

    public function testRedirectGuestsToConfiguresAuthenticationExceptionFallbackPerRequest(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->redirectGuestsTo(fn (Request $request) => $request->headers->get('X-Tenant') === 'admin'
            ? '/admin/login'
            : '/login');

        $this->assertSame(
            '/admin/login',
            (new AuthenticationException)->redirectTo(Request::create('/', server: ['HTTP_X_TENANT' => 'admin']))
        );

        $this->assertSame(
            '/login',
            (new AuthenticationException)->redirectTo(Request::create('/'))
        );
    }

    public function testRedirectGuestsToCanBeConfiguredThroughFacade(): void
    {
        AuthFacade::swap(new AuthManager($this->getContainer()));

        AuthFacade::redirectGuestsTo('/facade-login');

        $this->assertSame('/facade-login', (new AuthenticationException)->redirectTo(Request::create('/')));
    }

    public function testRedirectGuestsToAcceptsNull(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->redirectGuestsTo(null);

        $this->assertNull((new AuthenticationException)->redirectTo(Request::create('/')));
    }

    public function testRedirectGuestsToNullCanBeConfiguredThroughFacade(): void
    {
        AuthFacade::swap(new AuthManager($this->getContainer()));

        AuthFacade::redirectGuestsTo(null);

        $this->assertNull((new AuthenticationException)->redirectTo(Request::create('/')));
    }

    public function testRedirectUsersToConfiguresRedirectIfAuthenticatedMiddlewarePerRequest(): void
    {
        $manager = new AuthManager($this->getContainer());
        $manager->redirectUsersTo(fn (Request $request) => $request->headers->get('X-Tenant') === 'admin'
            ? '/admin'
            : '/dashboard');

        $guard = Double::for(Guard::class)->strict();
        $guard->allows('check')->returns(true);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->allows('guard')->returns($guard);
        AuthFacade::swap($factory);

        $response = (new RedirectIfAuthenticated)->handle(
            Request::create('/login', server: ['HTTP_X_TENANT' => 'admin']),
            fn () => null
        );

        $this->assertStringContainsString('/admin', $response->headers->get('Location'));
    }

    public function testRedirectToConfiguresBothRedirectSides(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->redirectTo(guests: '/login', users: '/dashboard');

        $this->assertSame('/login', (new AuthenticationException)->redirectTo(Request::create('/')));

        $guard = Double::for(Guard::class)->strict();
        $guard->allows('check')->returns(true);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->allows('guard')->returns($guard);
        AuthFacade::swap($factory);

        $response = (new RedirectIfAuthenticated)->handle(Request::create('/login'), fn () => null);

        $this->assertStringContainsString('/dashboard', $response->headers->get('Location'));
    }

    public function testRedirectToNullLeavesGuestRedirectUnchanged(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->redirectGuestsTo('/login');
        $manager->redirectTo(guests: null);

        $this->assertSame('/login', (new AuthenticationException)->redirectTo(Request::create('/')));
    }

    public function testRedirectConfigurationUsesMostRecentHighLevelRegistration(): void
    {
        $manager = new AuthManager($this->getContainer());

        $manager->redirectGuestsTo('/first-login');
        $manager->redirectGuestsTo('/second-login');

        $this->assertSame('/second-login', (new AuthenticationException)->redirectTo(Request::create('/')));

        $manager->redirectUsersTo('/first-dashboard');
        $manager->redirectUsersTo('/second-dashboard');

        $guard = Double::for(Guard::class)->strict();
        $guard->allows('check')->returns(true);

        $factory = Double::for(AuthFactory::class)->strict();
        $factory->allows('guard')->returns($guard);
        AuthFacade::swap($factory);

        $response = (new RedirectIfAuthenticated)->handle(Request::create('/login'), fn () => null);

        $this->assertStringContainsString('/second-dashboard', $response->headers->get('Location'));
    }

    public function testGuardCachesResolvedInstances(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $manager->extend('bar', fn () => Double::for(Guard::class)->strict());

        $guard1 = $manager->guard('foo');
        $guard2 = $manager->guard('foo');

        $this->assertSame($guard1, $guard2);
    }

    public function testHasResolvedGuardsReturnsFalseWhenEmpty(): void
    {
        $manager = new AuthManager($this->getContainer());

        $this->assertFalse($manager->hasResolvedGuards());
    }

    public function testHasResolvedGuardsReturnsTrueAfterResolving(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $manager->extend('bar', fn () => Double::for(Guard::class)->strict());
        $manager->guard('foo');

        $this->assertTrue($manager->hasResolvedGuards());
    }

    public function testForgetGuardsClearsCache(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $manager->extend('bar', fn () => Double::for(Guard::class)->strict());
        $manager->guard('foo');

        $this->assertTrue($manager->hasResolvedGuards());

        $manager->forgetGuards();

        $this->assertFalse($manager->hasResolvedGuards());
        $this->assertEmpty($manager->getGuards());
    }

    public function testGetGuardsReturnsAllResolved(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);
        $container->make('config')
            ->set('auth.guards.baz', ['driver' => 'bar']);

        $manager->extend('bar', fn () => Double::for(Guard::class)->strict());
        $manager->guard('foo');
        $manager->guard('baz');

        $guards = $manager->getGuards();

        $this->assertCount(2, $guards);
        $this->assertArrayHasKey('foo', $guards);
        $this->assertArrayHasKey('baz', $guards);
    }

    public function testSetApplicationReplacesContainer(): void
    {
        $manager = new AuthManager($container1 = $this->getContainer());
        $container2 = $this->getContainer();
        $container2->make('config')->set('auth.defaults.guard', 'api');

        $manager->setApplication($container2);

        $this->assertSame('api', $manager->getDefaultDriver());
    }

    public function testResolveThrowsForUndefinedGuard(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Auth guard [missing] is not defined.');

        $manager = new AuthManager($this->getContainer());
        $manager->guard('missing');
    }

    public function testResolveThrowsForUndefinedDriver(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Auth driver [unknown] for guard [foo] is not defined.');

        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'unknown']);

        $manager->guard('foo');
    }

    public function testMagicCallDelegatesToDefaultGuard(): void
    {
        $manager = new AuthManager($container = $this->getContainer());
        $container->make('config')
            ->set('auth.defaults.guard', 'foo');
        $container->make('config')
            ->set('auth.guards.foo', ['driver' => 'bar']);

        $guard = Double::for(Guard::class)->strict();
        $guard->expects('check')->returns(true);

        $manager->extend('bar', fn () => $guard);

        $this->assertTrue($manager->check());
    }

    public function testClearUserCacheIsNoOpForCustomGuardWithoutProvider(): void
    {
        $manager = new AuthManager($container = $this->getContainer([
            'guards' => [
                'api' => ['driver' => 'custom'],
            ],
        ]));

        $guard = Double::for(Guard::class)->strict();
        $guard->expects('getProvider')->returns(null);
        $manager->extend('custom', fn () => $guard);

        $manager->clearUserCache(42, 'api');
    }

    public function testClearUserCacheUsesSpecifiedGuardProvider(): void
    {
        $manager = new AuthManager($container = $this->getContainer([
            'defaults' => [
                'guard' => 'web',
            ],
            'guards' => [
                'web' => ['driver' => 'token', 'provider' => 'users'],
                'admin' => ['driver' => 'token', 'provider' => 'admins'],
            ],
            'providers' => [
                'users' => [
                    'driver' => 'eloquent',
                    'model' => AuthManagerCacheUserStub::class,
                    'cache' => ['enabled' => true, 'store' => 'web-store'],
                ],
                'admins' => [
                    'driver' => 'eloquent',
                    'model' => AuthManagerCacheAdminStub::class,
                    'cache' => ['enabled' => true, 'store' => 'admin-store', 'prefix' => 'admin_users'],
                ],
            ],
        ]));

        Container::setInstance($container);
        $container->instance('hash', Double::for(HashContract::class)->strict());

        $cacheManager = Double::for(CacheManager::class)->strict();
        $adminRepo = Double::for(CacheRepository::class)->strict();
        $coordinator = Double::for(ModelCacheCoordinator::class)->strict();
        $coordinator->expects('invalidate')
            ->with(Argument::same($adminRepo), 'admin_users:' . AuthManagerCacheAdminStub::class . ':42');
        $cacheManager->allows('store')->with('admin-store')->returns($adminRepo);
        $container->instance('cache', $cacheManager);
        $container->instance(ModelCacheCoordinator::class, $coordinator);

        $manager->clearUserCache(42, 'admin');
    }

    public function testClearUserCacheAcceptsAnEnumGuardIdentifier(): void
    {
        $manager = new AuthManager($container = $this->getContainer([
            'guards' => [
                'admin' => ['driver' => 'custom'],
            ],
        ]));
        $provider = Double::for(EloquentUserProvider::class)->strict();
        $provider->expects('clearUserCache')->with(42);
        $guard = Double::for(TokenGuard::class)->strict();
        $guard->expects('getProvider')->returns($provider);
        $manager->extend('custom', fn () => $guard);

        $manager->clearUserCache(42, AuthManagerGuardEnum::Admin);
    }

    public function testClearUserCacheUsesDefaultGuardAndRespectsResolver(): void
    {
        $manager = new AuthManager($container = $this->getContainer([
            'defaults' => [
                'guard' => 'web',
            ],
            'guards' => [
                'web' => ['driver' => 'token', 'provider' => 'users'],
            ],
            'providers' => [
                'users' => [
                    'driver' => 'eloquent',
                    'model' => AuthManagerCacheUserStub::class,
                    'cache' => ['enabled' => true, 'store' => 'web-store'],
                ],
            ],
        ]));

        Container::setInstance($container);
        $container->instance('hash', Double::for(HashContract::class)->strict());

        $cacheManager = Double::for(CacheManager::class)->strict();
        $repo = Double::for(CacheRepository::class)->strict();
        $coordinator = Double::for(ModelCacheCoordinator::class)->strict();
        $coordinator->expects('invalidate')
            ->with(Argument::same($repo), EloquentUserProvider::DEFAULT_CACHE_PREFIX . ':' . AuthManagerCacheUserStub::class . ':tenant:42');
        $cacheManager->allows('store')->with('web-store')->returns($repo);
        $container->instance('cache', $cacheManager);
        $container->instance(ModelCacheCoordinator::class, $coordinator);

        EloquentUserProvider::resolveUserCacheKeyUsing(
            fn (mixed $identifier, string $model, ?array $scope): string => 'tenant:' . $identifier,
        );

        $manager->clearUserCache(42);
    }

    public function testForgetGuardsDoesNotAccumulateAuthCacheDescriptors(): void
    {
        $manager = new AuthManager($container = $this->getContainer([
            'defaults' => [
                'guard' => 'api',
            ],
            'guards' => [
                'api' => ['driver' => 'token', 'provider' => 'users'],
            ],
            'providers' => [
                'users' => [
                    'driver' => 'eloquent',
                    'model' => AuthManagerCacheUserStub::class,
                    'cache' => ['enabled' => true, 'store' => 'redis'],
                ],
            ],
        ]));

        Container::setInstance($container);
        $container->instance('hash', Double::for(HashContract::class)->strict());

        $cacheManager = Double::for(CacheManager::class)->strict();
        $firstRepo = Double::for(CacheRepository::class)->strict();
        $firstRepo->allows('getStore')->returns(Double::for(RedisStore::class)->strict());
        $secondRepo = Double::for(CacheRepository::class)->strict();
        $secondRepo->allows('getStore')->returns(Double::for(RedisStore::class)->strict());
        $cacheManager->allows('store')->with('redis')->returns($firstRepo, $secondRepo);
        $container->instance('cache', $cacheManager);
        $container->instance(ModelCacheCoordinator::class, new ModelCacheCoordinator($container));

        $firstGuard = $manager->guard('api');

        $manager->forgetGuards();

        $secondGuard = $manager->guard('api');

        $this->assertNotSame($firstGuard, $secondGuard);

        $reflection = new ReflectionClass(EloquentUserProvider::class);
        $descriptors = $reflection->getStaticPropertyValue('cachedProviders');

        $this->assertArrayHasKey(AuthManagerCacheUserStub::class, $descriptors);
        $this->assertCount(1, $descriptors[AuthManagerCacheUserStub::class]);
    }

    /**
     * Create a container with the given auth configuration.
     */
    protected function getContainer(array $authConfig = []): Container
    {
        $container = new Container;
        $container->instance('config', new Repository([
            'auth' => $authConfig,
        ]));
        $validator = Double::for(ModelCacheStoreValidator::class)->strict();
        $validator->allows('validate');
        $container->instance(ModelCacheStoreValidator::class, $validator);

        return $container;
    }
}

class AuthManagerCacheUserStub extends FoundationUser
{
}

class AuthManagerCacheAdminStub extends FoundationUser
{
}

enum AuthManagerGuardEnum: string
{
    case Admin = 'admin';
}
