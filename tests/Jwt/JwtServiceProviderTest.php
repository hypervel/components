<?php

declare(strict_types=1);

namespace Hypervel\Tests\Jwt;

use Hypervel\Auth\AuthManager;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Http\Request;
use Hypervel\Jwt\Blacklist;
use Hypervel\Jwt\Contracts\BlacklistContract;
use Hypervel\Jwt\Contracts\ManagerContract;
use Hypervel\Jwt\Contracts\StorageContract;
use Hypervel\Jwt\Contracts\TokenExtractor;
use Hypervel\Jwt\Http\Parser\AuthHeaders;
use Hypervel\Jwt\Http\Parser\Cookie;
use Hypervel\Jwt\Http\Parser\InputSource;
use Hypervel\Jwt\Http\Parser\Parser;
use Hypervel\Jwt\JwtGuard;
use Hypervel\Jwt\JwtServiceProvider;
use Hypervel\Jwt\Providers\Lcobucci;
use Hypervel\Jwt\Storage\CacheStorage;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Date;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;

use function openssl_pkey_export;
use function openssl_pkey_get_details;
use function openssl_pkey_new;

class JwtServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            JwtServiceProvider::class,
        ];
    }

    public function testParserUsesSeparateInputAndCookieNames(): void
    {
        config([
            'jwt.token' => 'api_token',
            'jwt.cookie_key_name' => 'jwt_cookie',
            'jwt.parser' => [InputSource::class, Cookie::class],
        ]);

        /** @var Parser $parser */
        $parser = $this->app->make(Parser::class);

        $this->assertSame('input-token', $parser->parseToken(Request::create('/?api_token=input-token')));
        $this->assertSame('cookie-token', $parser->parseToken(Request::create('/', 'GET', cookies: [
            'jwt_cookie' => 'cookie-token',
        ])));
        $this->assertNull($parser->parseToken(Request::create('/?jwt_cookie=input-token', 'GET', cookies: [
            'api_token' => 'cookie-token',
        ])));
    }

    public function testParserResolvesCustomExtractorsFromTheContainer(): void
    {
        config([
            'jwt.parser' => [AuthHeaders::class, JwtServiceProviderAccessTokenHeader::class],
        ]);

        /** @var Parser $parser */
        $parser = $this->app->make(Parser::class);

        $this->assertSame('custom-token', $parser->parseToken(Request::create('/', 'GET', server: [
            'HTTP_X_ACCESS_TOKEN' => 'custom-token',
        ])));
        $this->assertNull($parser->parseToken(Request::create('/')));
    }

    public function testJwtMiddlewareAliasesAreNotRegistered(): void
    {
        $middleware = $this->app->make('router')->getMiddleware();

        $this->assertArrayNotHasKey('jwt.refresh', $middleware);
        $this->assertArrayNotHasKey('jwt.renew', $middleware);
        $this->assertArrayNotHasKey('jwt.auth', $middleware);
        $this->assertArrayNotHasKey('jwt.check', $middleware);
    }

    public function testShippedJwtGuardInheritsGlobalTtl(): void
    {
        $this->app->make('config')->set('jwt.ttl', 45);

        /** @var JwtGuard $guard */
        $guard = $this->app->make(AuthManager::class)->guard('jwt');

        $this->assertSame(45, $guard->getTTL());
    }

    public function testGuardReceivesExplicitNullTtlAndDispatcher(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.defaults.guard', 'jwt');
        $config->set('auth.guards.jwt', [
            'driver' => 'jwt',
            'provider' => 'users',
            'ttl' => null,
        ]);
        $config->set('auth.providers.users', [
            'driver' => 'jwt-test-provider',
        ]);

        $this->app->instance('jwt', Double::for(ManagerContract::class)->strict());

        /** @var AuthManager $authManager */
        $authManager = $this->app->make(AuthManager::class);
        $authManager->provider('jwt-test-provider', fn () => Double::for(UserProvider::class)->strict());

        /** @var JwtGuard $guard */
        $guard = $authManager->guard('jwt');

        $this->assertNull($guard->getTTL());
        $this->assertSame($this->app->make('events'), $guard->getDispatcher());
    }

    public function testGuardReceivesNumericPerGuardTtl(): void
    {
        $config = $this->app->make('config');
        $config->set('auth.defaults.guard', 'jwt');
        $config->set('auth.guards.jwt', [
            'driver' => 'jwt',
            'provider' => 'users',
            'ttl' => 15,
        ]);
        $config->set('auth.providers.users', [
            'driver' => 'jwt-test-provider',
        ]);

        $this->app->instance('jwt', Double::for(ManagerContract::class)->strict());

        /** @var AuthManager $authManager */
        $authManager = $this->app->make(AuthManager::class);
        $authManager->provider('jwt-test-provider', fn () => Double::for(UserProvider::class)->strict());

        /** @var JwtGuard $guard */
        $guard = $authManager->guard('jwt');

        $this->assertSame(15, $guard->getTTL());
    }

    #[TestWith(['jwt.ttl', 0])]
    #[TestWith(['jwt.refresh_ttl', -1])]
    #[TestWith(['jwt.leeway', -1])]
    #[TestWith(['jwt.blacklist_grace_period', -1])]
    public function testInvalidDurationFailsWhenResolvingItsService(string $setting, int $value): void
    {
        config([$setting => $value]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($setting);
        $this->app->make($setting === 'jwt.blacklist_grace_period' ? BlacklistContract::class : 'jwt');
    }

    public function testGuardRejectsUnsupportedTtlValue(): void
    {
        $this->app->make('config')->set('auth.guards.customers', [
            'driver' => 'jwt',
            'provider' => 'users',
            'ttl' => 'forever',
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(
            'JWT TTL for auth guard [customers] must be an integer or null.'
        );

        $this->app->make(AuthManager::class)->guard('customers');
    }

    #[DataProvider('blacklistStoreProvider')]
    public function testCacheStorageUsesTheConfiguredBlacklistStore(?string $store): void
    {
        $config = $this->app->make('config');
        $config->set('jwt.providers.storage', CacheStorage::class);
        $config->set('jwt.blacklist_enabled', true);
        $config->set('jwt.blacklist_store', $store);

        $repository = Double::for(CacheRepository::class)->strict();
        $repository->expects('supportsTags')->returns(false);
        $cache = Double::for(CacheFactory::class)->strict();
        $cache->expects('store')->with($store)->returns($repository);

        $this->app->instance('cache', $cache);
        $this->app->forgetInstance(BlacklistContract::class);

        $blacklist = $this->app->make(BlacklistContract::class);
        $storage = (new ReflectionProperty($blacklist, 'storage'))->getValue($blacklist);

        $this->assertInstanceOf(CacheStorage::class, $storage);
        $this->assertSame($repository, (new ReflectionProperty($storage, 'cache'))->getValue($storage));
    }

    /**
     * Provide blacklist cache store settings.
     *
     * @return array<string, array{null|string}>
     */
    public static function blacklistStoreProvider(): array
    {
        return [
            'default store' => [null],
            'named store' => ['redis'],
        ];
    }

    public function testCustomBlacklistStorageSkipsCacheStoreResolution(): void
    {
        $config = $this->app->make('config');
        $config->set('jwt.providers.storage', JwtServiceProviderCustomStorage::class);
        $config->set('jwt.blacklist_enabled', true);
        $config->set('jwt.blacklist_store', 'redis');
        $config->set('jwt.blacklist_grace_period', 0);
        $config->set('jwt.refresh_ttl', 20160);

        $cache = Double::for(CacheFactory::class)->strict();
        $cache->expects('store')->never();

        $this->app->instance('cache', $cache);
        $this->app->forgetInstance(BlacklistContract::class);

        $blacklist = $this->app->make(BlacklistContract::class);

        $this->assertInstanceOf(Blacklist::class, $blacklist);
    }

    public function testBlacklistReceivesGracePeriodFiniteRefreshTtlAndLeeway(): void
    {
        CarbonImmutable::setTestNow('2000-01-01T00:00:00.000000Z');

        $config = $this->app->make('config');
        $config->set('jwt.providers.storage', JwtServiceProviderCustomStorage::class);
        $config->set('jwt.blacklist_grace_period', 30);
        $config->set('jwt.refresh_ttl', 5);
        $config->set('jwt.leeway', 120);

        $this->app->forgetInstance(BlacklistContract::class);

        /** @var Blacklist $blacklist */
        $blacklist = $this->app->make(BlacklistContract::class);
        $storage = $this->app->make(JwtServiceProviderCustomStorage::class);
        $now = Date::now()->timestamp;

        $this->assertSame(30, $blacklist->getGracePeriod());
        $this->assertSame(5, $blacklist->getRefreshTTL());
        $this->assertTrue($blacklist->add([
            'exp' => $now + 600,
            'iat' => $now,
            'jti' => 'foo',
        ]));
        $this->assertSame(13 * 60, $storage->seconds);
    }

    public function testBlacklistReceivesNullRefreshTtl(): void
    {
        $config = $this->app->make('config');
        $config->set('jwt.providers.storage', JwtServiceProviderCustomStorage::class);
        $config->set('jwt.refresh_ttl', null);

        $this->app->forgetInstance(BlacklistContract::class);

        /** @var Blacklist $blacklist */
        $blacklist = $this->app->make(BlacklistContract::class);
        $storage = $this->app->make(JwtServiceProviderCustomStorage::class);

        $this->assertNull($blacklist->getRefreshTTL());
        $this->assertTrue($blacklist->add([
            'exp' => Date::now()->timestamp + 600,
            'iat' => Date::now()->timestamp,
            'jti' => 'foo',
        ]));
        $this->assertNull($storage->seconds);
    }

    public function testLcobucciDriverReceivesTheConfiguredSecretAlgorithmAndKeys(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp521r1']);
        openssl_pkey_export($key, $privateKey, 'passphrase');
        $keys = ['public' => openssl_pkey_get_details($key)['key'], 'private' => $privateKey, 'passphrase' => 'passphrase'];

        config([
            'jwt.secret' => 'some-secret',
            'jwt.algo' => 'ES512',
            'jwt.keys' => $keys,
        ]);

        $driver = $this->app->make('jwt')->driver();

        $this->assertInstanceOf(Lcobucci::class, $driver);
        $this->assertSame('some-secret', $driver->getSecret());
        $this->assertSame('ES512', $driver->getAlgo());
        $this->assertSame($keys, $driver->getKeys());
    }

    public function testProviderImplementationsUsePackageDefaultsWhenOmitted(): void
    {
        $config = $this->app->make('config');
        $config->set('jwt.providers', []);
        $config->set('jwt.secret', 'test-secret');
        $config->set('jwt.blacklist_enabled', false);
        $this->app->forgetInstance(BlacklistContract::class);
        $this->app->forgetInstance('jwt');

        $manager = $this->app->make('jwt');
        $blacklist = $this->app->make(BlacklistContract::class);

        $this->assertInstanceOf(Lcobucci::class, $manager->driver());
        $this->assertInstanceOf(
            CacheStorage::class,
            (new ReflectionProperty($blacklist, 'storage'))->getValue($blacklist),
        );
    }
}

class JwtServiceProviderCustomStorage implements StorageContract
{
    public ?int $seconds;

    public function add(string $key, mixed $value, ?int $seconds): bool
    {
        $this->seconds = $seconds;

        return true;
    }

    public function forever(string $key, mixed $value): bool
    {
        throw new LogicException('Only forced revocation may replace an entry.');
    }

    public function get(string $key): mixed
    {
        return null;
    }

    public function destroy(string $key): void
    {
    }

    public function flush(): void
    {
    }
}

class JwtServiceProviderAccessTokenHeader implements TokenExtractor
{
    /**
     * Read the token from the custom header.
     */
    public function parseToken(Request $request): ?string
    {
        return $request->headers->get('X-Access-Token');
    }
}
