<?php

declare(strict_types=1);

namespace Hypervel\Tests\Auth;

use BackedEnum;
use Hypervel\Auth\AuthManager;
use Hypervel\Auth\Passwords\DatabaseTokenRepository;
use Hypervel\Auth\Passwords\PasswordBroker as PasswordBrokerImplementation;
use Hypervel\Auth\Passwords\PasswordBrokerManager;
use Hypervel\Cache\Repository as CacheRepository;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Auth\PasswordBroker as PasswordBrokerContract;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Hashing\Hasher;
use Hypervel\Database\Connection;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

use function base64_encode;
use function Hypervel\Coroutine\parallel;
use function str_repeat;
use function usleep;

class AuthPasswordBrokerManagerTest extends TestCase
{
    use VerifiesDoubles;

    public function testResolveBrokerNameForGuardReturnsDeclaredBroker(): void
    {
        $manager = new PasswordBrokerManager($this->makeContainer([
            'auth' => [
                'guards' => [
                    'staff' => [
                        'passwords' => 'staff',
                    ],
                ],
            ],
        ]));

        $this->assertSame('staff', $manager->resolveBrokerNameForGuard('staff'));
    }

    public function testResolveBrokerNameForGuardReturnsNullWhenAbsent(): void
    {
        $manager = new PasswordBrokerManager($this->makeContainer([
            'auth' => [
                'guards' => [
                    'staff' => [],
                ],
            ],
        ]));

        $this->assertNull($manager->resolveBrokerNameForGuard('staff'));
    }

    public function testResolveBrokerNameForGuardReturnsNullWhenExplicitlyNull(): void
    {
        $manager = new PasswordBrokerManager($this->makeContainer([
            'auth' => [
                'guards' => [
                    'staff' => [
                        'passwords' => null,
                    ],
                ],
            ],
        ]));

        $this->assertNull($manager->resolveBrokerNameForGuard('staff'));
    }

    public function testResolveBrokerNameForGuardReturnsNullForEmptyString(): void
    {
        $manager = new PasswordBrokerManager($this->makeContainer([
            'auth' => [
                'guards' => [
                    'staff' => [
                        'passwords' => '',
                    ],
                ],
            ],
        ]));

        $this->assertNull($manager->resolveBrokerNameForGuard('staff'));
    }

    #[DataProvider('malformedPasswordBrokerProvider')]
    public function testResolveBrokerNameForGuardFailsFastOnMalformedValues(mixed $broker): void
    {
        $manager = new PasswordBrokerManager($this->makeContainer([
            'auth' => [
                'guards' => [
                    'staff' => [
                        'passwords' => $broker,
                    ],
                ],
            ],
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Configuration value for key [auth.guards.staff.passwords] must be a string');

        $manager->resolveBrokerNameForGuard('staff');
    }

    /**
     * Provide malformed password broker names.
     */
    public static function malformedPasswordBrokerProvider(): array
    {
        return [
            'integer' => [123],
            'array' => [['users']],
        ];
    }

    public function testDefaultDriverResolvesFromCurrentDefaultGuard(): void
    {
        $container = $this->makeContainer([
            'auth' => [
                'guards' => [
                    'web' => [
                        'passwords' => 'users',
                    ],
                ],
            ],
        ]);
        $container->instance(AuthFactory::class, $this->mockAuthFactory('web'));

        $this->assertSame('users', (new PasswordBrokerManager($container))->getDefaultDriver());
    }

    public function testDefaultDriverResolvesFromShippedWebGuard(): void
    {
        $container = $this->makeContainer([
            'auth' => require __DIR__ . '/../../src/foundation/config/auth.php',
        ]);
        $container->instance(AuthFactory::class, $this->mockAuthFactory('web'));

        $this->assertSame('users', (new PasswordBrokerManager($container))->getDefaultDriver());
    }

    public function testDefaultDriverAcceptsFalseyBrokerNames(): void
    {
        $container = $this->makeContainer([
            'auth' => [
                'guards' => [
                    'web' => [
                        'passwords' => '0',
                    ],
                ],
            ],
        ]);
        $container->instance(AuthFactory::class, $this->mockAuthFactory('web'));

        $this->assertSame('0', (new PasswordBrokerManager($container))->getDefaultDriver());
    }

    public function testResolveBrokerNameForGuardAcceptsEnumIdentifiers(): void
    {
        $manager = new PasswordBrokerManager($this->makeContainer([
            'auth' => [
                'guards' => [
                    'staff' => [
                        'passwords' => 'staff-broker',
                    ],
                    'Api' => [
                        'passwords' => 'api-broker',
                    ],
                ],
            ],
        ]));

        $this->assertSame('staff-broker', $manager->resolveBrokerNameForGuard(AuthPasswordBrokerStringEnum::Staff));
        $this->assertSame('api-broker', $manager->resolveBrokerNameForGuard(AuthPasswordBrokerUnitEnum::Api));
    }

    public function testDefaultDriverThrowsWhenGuardDeclaresNoBroker(): void
    {
        $container = $this->makeContainer([
            'auth' => [
                'guards' => [
                    'web' => [],
                ],
            ],
        ]);
        $container->instance(AuthFactory::class, $this->mockAuthFactory('web'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Auth guard [web] does not declare a passwords broker. Set auth.guards.web.passwords.');

        (new PasswordBrokerManager($container))->getDefaultDriver();
    }

    public function testSetDefaultDriverOverridesGuardDeclaration(): void
    {
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->expects('getDefaultDriver')->never();

        $container = $this->makeContainer([
            'auth' => [
                'guards' => [
                    'web' => [
                        'passwords' => 'users',
                    ],
                ],
            ],
        ]);
        $container->instance(AuthFactory::class, $auth);

        $manager = new PasswordBrokerManager($container);
        $manager->setDefaultDriver('other');

        $this->assertSame('other', $manager->getDefaultDriver());
    }

    #[DataProvider('backedBrokerNames')]
    public function testBrokerCanResolveBackedEnum(BackedEnum $name, string $expected): void
    {
        $broker = Double::for(PasswordBrokerContract::class)->strict();
        $manager = new AuthPasswordBrokerManagerStub(new Container);
        $manager->resolvedBroker = $broker;

        $this->assertSame($broker, $manager->broker($name));
        $this->assertSame($broker, $manager->broker($expected));
        $this->assertSame([$expected], $manager->resolvedNames);
    }

    /**
     * Provide backed enum broker names.
     */
    public static function backedBrokerNames(): array
    {
        return [
            'string backed' => [AuthPasswordBrokerStringEnum::Users, 'users'],
            'integer backed zero' => [AuthPasswordBrokerIntEnum::Zero, '0'],
        ];
    }

    #[DataProvider('backedBrokerNames')]
    public function testSetDefaultDriverAcceptsBackedEnum(BackedEnum $name, string $expected): void
    {
        $manager = new PasswordBrokerManager(new Container);

        $manager->setDefaultDriver($name);

        $this->assertSame($expected, $manager->getDefaultDriver());
    }

    public function testSetDefaultDriverIsCoroutineIsolated(): void
    {
        $container = $this->makeContainer([
            'auth' => [
                'guards' => [
                    'web' => [
                        'passwords' => 'users',
                    ],
                ],
            ],
        ]);
        $container->instance(AuthFactory::class, $this->mockAuthFactory('web'));

        $manager = new PasswordBrokerManager($container);

        [$firstBroker, $secondBroker, $defaultBroker] = parallel([
            function () use ($manager): string {
                $manager->setDefaultDriver('first');
                usleep(5000);

                return $manager->getDefaultDriver();
            },
            function () use ($manager): string {
                $manager->setDefaultDriver('second');
                usleep(5000);

                return $manager->getDefaultDriver();
            },
            function () use ($manager): string {
                usleep(5000);

                return $manager->getDefaultDriver();
            },
        ]);

        $this->assertSame('first', $firstBroker);
        $this->assertSame('second', $secondBroker);
        $this->assertSame('users', $defaultBroker);
    }

    public function testBrokerWithExplicitNameBypassesDefaultResolution(): void
    {
        $container = $this->makeContainer([
            'app' => [
                'key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ],
            'auth' => [
                'timebox_duration' => 200000,
                'passwords' => [
                    'staff' => ['admins' => ['driver' => 'wrong']],
                    'staff.admins' => [
                        'driver' => 'database',
                        'provider' => 'admins',
                        'table' => 'admin_password_reset_tokens',
                        'connection' => 'passwords',
                    ],
                ],
            ],
        ]);
        $container->instance('auth', $auth = Double::for(AuthManager::class)->strict());
        $container->instance('db', $database = Double::for(ConnectionResolverInterface::class)->strict());
        $container->instance('hash', Double::for(Hasher::class)->strict());

        $auth->expects('createUserProvider')
            ->with('admins')
            ->returns(Double::for(UserProvider::class)->strict());
        $connection = Double::for(Connection::class)->strict();
        $resolutions = 0;
        $database->expects('connection')
            ->with('passwords')
            ->resolves(function () use (&$resolutions, $connection) {
                ++$resolutions;

                return $connection;
            });

        $broker = (new PasswordBrokerManager($container))->broker('staff.admins');
        $repository = (new ReflectionProperty($broker, 'tokens'))->getValue($broker);

        $this->assertInstanceOf(PasswordBrokerContract::class, $broker);
        $this->assertSame(0, $resolutions);
        $this->assertSame($connection, $repository->getConnection());
        $this->assertSame(1, $resolutions);
    }

    public function testBrokerWithExplicitFalseyNameDoesNotFallBackToDefaultDriver(): void
    {
        $container = $this->makeContainer([
            'app' => [
                'key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ],
            'auth' => [
                'timebox_duration' => 200000,
                'passwords' => [
                    '0' => [
                        'driver' => 'database',
                        'provider' => 'zero',
                        'table' => 'zero_password_reset_tokens',
                    ],
                ],
            ],
        ]);
        $container->instance('auth', $auth = Double::for(AuthManager::class)->strict());
        $container->instance('db', $database = Double::for(ConnectionResolverInterface::class)->strict());
        $container->instance('hash', Double::for(Hasher::class)->strict());

        $auth->expects('createUserProvider')
            ->with('zero')
            ->returns(Double::for(UserProvider::class)->strict());
        $database->expects('connection')->never();

        $this->assertInstanceOf(PasswordBrokerContract::class, (new PasswordBrokerManager($container))->broker('0'));
    }

    public function testBrokerWithEmptyNameUsesDefaultDriver(): void
    {
        $broker = Double::for(PasswordBrokerContract::class)->strict();
        $manager = new AuthPasswordBrokerManagerStub(new Container);
        $manager->resolvedBroker = $broker;
        $manager->setDefaultDriver('users');

        $this->assertSame($broker, $manager->broker(''));
        $this->assertSame(['users'], $manager->resolvedNames);
    }

    public function testShippedDatabaseBrokerUsesDefaultConnection(): void
    {
        $container = $this->makeContainer([
            'app' => [
                'key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ],
            'auth' => require __DIR__ . '/../../src/foundation/config/auth.php',
        ]);
        $container->instance('auth', $auth = Double::for(AuthManager::class)->strict());
        $container->instance('db', $database = Double::for(ConnectionResolverInterface::class)->strict());
        $container->instance('hash', Double::for(Hasher::class)->strict());

        $auth->expects('createUserProvider')
            ->with('users')
            ->returns(Double::for(UserProvider::class)->strict());
        $connection = Double::for(Connection::class)->strict();
        $database->expects('getDefaultConnection')->returns('primary');
        $database->expects('connection')->with('primary')->returns($connection);

        $broker = (new PasswordBrokerManager($container))->broker('users');
        $repository = (new ReflectionProperty($broker, 'tokens'))->getValue($broker);

        $this->assertInstanceOf(PasswordBrokerContract::class, $broker);
        $this->assertSame($connection, $repository->getConnection());
    }

    public function testBrokerUsesDefaultExpiryAndThrottleWhenOmitted(): void
    {
        $container = $this->makeContainer([
            'app' => [
                'key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ],
            'auth' => [
                'timebox_duration' => 200000,
                'passwords' => [
                    'users' => [
                        'driver' => 'database',
                        'provider' => 'users',
                        'table' => 'password_reset_tokens',
                    ],
                ],
            ],
        ]);
        $container->instance('auth', $auth = Double::for(AuthManager::class)->strict());
        $container->instance('db', $database = Double::for(ConnectionResolverInterface::class)->strict());
        $container->instance('hash', Double::for(Hasher::class)->strict());

        $auth->expects('createUserProvider')
            ->with('users')
            ->returns(Double::for(UserProvider::class)->strict());
        $database->expects('connection')->never();

        $broker = (new PasswordBrokerManager($container))->broker('users');
        $repository = (new ReflectionProperty($broker, 'tokens'))->getValue($broker);

        $this->assertInstanceOf(DatabaseTokenRepository::class, $repository);
        $this->assertSame(
            PasswordBrokerManager::DEFAULT_EXPIRE_MINUTES * 60,
            (new ReflectionProperty($repository, 'expires'))->getValue($repository),
        );
        $this->assertSame(0, (new ReflectionProperty($repository, 'throttle'))->getValue($repository));
    }

    #[DataProvider('defaultCacheStoreProvider')]
    public function testCacheBrokerUsesDefaultStore(array $broker): void
    {
        $container = $this->makeContainer([
            'app' => [
                'key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ],
            'auth' => [
                'timebox_duration' => 200000,
                'passwords' => [
                    'users' => $broker,
                ],
            ],
        ]);
        $container->instance('auth', $auth = Double::for(AuthManager::class)->strict());
        $container->instance('cache', $cache = Double::for(CacheFactory::class)->strict());
        $container->instance('hash', Double::for(Hasher::class)->strict());

        $auth->expects('createUserProvider')
            ->with('users')
            ->returns(Double::for(UserProvider::class)->strict());
        $cache->expects('store')
            ->with(null)
            ->returns(Double::for(CacheRepository::class)->strict());

        $this->assertInstanceOf(
            PasswordBrokerContract::class,
            (new PasswordBrokerManager($container))->broker('users')
        );
    }

    /**
     * Provide cache broker configurations that use the default store.
     */
    public static function defaultCacheStoreProvider(): array
    {
        $broker = [
            'driver' => 'cache',
            'provider' => 'users',
        ];

        return [
            'omitted' => [$broker],
            'explicit null' => [$broker + ['store' => null]],
        ];
    }

    public function testBrokerRejectsUnknownDriver(): void
    {
        $container = $this->makeContainer([
            'app' => [
                'key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ],
            'auth' => [
                'passwords' => [
                    'users' => [
                        'driver' => 'unknown',
                        'provider' => 'users',
                    ],
                ],
            ],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Password resetter driver [unknown] is not defined.');

        (new PasswordBrokerManager($container))->broker('users');
    }

    public function testRefreshingDispatcherUpdatesOnlyConcreteResolvedBrokers(): void
    {
        $manager = new AuthPasswordBrokerManagerStub(new Container);
        $concreteBroker = Double::for(PasswordBrokerImplementation::class)->strict();
        $customBroker = Double::for(PasswordBrokerContract::class)->strict();
        $events = Double::for(Dispatcher::class)->strict();
        $concreteBroker->expects('setDispatcher')->with(Argument::same($events));
        $manager->seedBroker('concrete', $concreteBroker);
        $manager->seedBroker('custom', $customBroker);

        $manager->refreshEventDispatcher($events);

        $this->assertSame($customBroker, $manager->broker('custom'));
    }

    public function testBrokerFailsFastWhenAppKeyIsNotConfigured(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Configuration value for key [app.key] must be a string, NULL given.');

        $container = new Container;
        $container->instance('config', new Repository([
            'app' => [
                'key' => null,
            ],
            'auth' => [
                'passwords' => [
                    'users' => [
                        'driver' => 'database',
                        'provider' => 'users',
                        'table' => 'password_reset_tokens',
                    ],
                ],
            ],
        ]));

        (new PasswordBrokerManager($container))->broker('users');
    }

    /**
     * Create a container with config.
     */
    private function makeContainer(array $config): Container
    {
        $container = new Container;
        $container->instance('config', new Repository($config));

        return $container;
    }

    /**
     * Create a mock auth factory returning the given default guard.
     */
    private function mockAuthFactory(string $guard): AuthFactory
    {
        $auth = Double::for(AuthFactory::class)->strict();
        $auth->allows('getDefaultDriver')->returns($guard);

        return $auth;
    }
}

class AuthPasswordBrokerManagerStub extends PasswordBrokerManager
{
    public PasswordBrokerContract $resolvedBroker;

    /** @var list<string> */
    public array $resolvedNames = [];

    /**
     * Seed a resolved broker.
     */
    public function seedBroker(string $name, PasswordBrokerContract $broker): void
    {
        $this->brokers[$name] = $broker;
    }

    /**
     * Resolve the configured broker stub.
     */
    protected function resolve(string $name): PasswordBrokerContract
    {
        $this->resolvedNames[] = $name;

        return $this->resolvedBroker;
    }
}

enum AuthPasswordBrokerStringEnum: string
{
    case Users = 'users';
    case Staff = 'staff';
}

enum AuthPasswordBrokerIntEnum: int
{
    case Zero = 0;
}

enum AuthPasswordBrokerUnitEnum
{
    case Api;
}
