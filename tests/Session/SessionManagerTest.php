<?php

declare(strict_types=1);

namespace Hypervel\Tests\Session;

use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Encryption\Encrypter;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Session\DatabaseSessionHandler;
use Hypervel\Session\EncryptedStore;
use Hypervel\Session\RedisSessionHandler;
use Hypervel\Session\SessionManager;
use Hypervel\Session\Store;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionProperty;
use SessionHandlerInterface;

class SessionManagerTest extends TestCase
{
    use VerifiesDoubles;

    // REMOVED: CacheBasedSessionHandlerTest; Redis sessions use a dedicated handler,
    // and the APC, Memcached and DynamoDB session drivers are unsupported.

    public function testSetDefaultDriverAcceptsBackedEnum(): void
    {
        $container = $this->getContainer(['session' => ['driver' => 'file']]);

        $manager = new SessionManager($container);
        $manager->setDefaultDriver(SessionDriverName::Array);

        $this->assertSame('array', $container->make('config')->get('session.driver'));
    }

    public function testEnumDefaultDriverIsNormalizedWithoutTreatingZeroAsAbsent(): void
    {
        $manager = new SessionManager($this->getContainer([
            'session' => [
                'driver' => 'array',
                'lifetime' => 120,
                'cookie' => 'session',
                'encrypt' => false,
                'serialization' => 'php',
            ],
        ]));

        $manager->extend('0', fn () => Double::for(SessionHandlerInterface::class)->strict());
        $manager->setDefaultDriver(SessionIntegerIdentifier::Zero);

        $this->assertSame('0', $manager->getDefaultDriver());
        $this->assertSame($manager->driver('0'), $manager->driver());
    }

    public function testDatabaseDriverLeavesConnectionUnsetByDefault(): void
    {
        $manager = new SessionManager($this->getContainer([
            'session.driver' => 'database',
            'session.connection' => null,
            'session.table' => 'sessions',
            'session.lifetime' => 120,
            'session.cookie' => 'session',
            'session.encrypt' => false,
            'session.serialization' => 'php',
        ]));

        $store = $manager->driver();

        $this->assertInstanceOf(Store::class, $store);
        $this->assertInstanceOf(DatabaseSessionHandler::class, $this->handlerFromStore($store));
        $this->assertNull($this->databaseConnectionFromHandler($this->handlerFromStore($store)));
    }

    public function testRedisDriverUsesConfiguredSessionPrefix(): void
    {
        $container = $this->getContainer([
            'session.driver' => 'redis',
            'session.connection' => null,
            'session.lifetime' => 120,
            'session.cookie' => 'session',
            'session.encrypt' => false,
            'session.serialization' => 'php',
            'session.prefix' => 'application_session:',
            'cache.prefix' => 'cache_prefix',
        ]);
        $container->instance(RedisFactory::class, Double::for(RedisFactory::class)->strict());

        $sessionStore = (new SessionManager($container))->driver();
        $handler = $this->handlerFromStore($sessionStore);

        $this->assertInstanceOf(Store::class, $sessionStore);
        $this->assertInstanceOf(RedisSessionHandler::class, $handler);
        $this->assertSame('session', $this->propertyFromObject($handler, 'connection'));
        $this->assertSame('application_session:', $this->propertyFromObject($handler, 'prefix'));
        $this->assertSame(120, $this->propertyFromObject($handler, 'minutes'));
        $this->assertFalse($container->bound('cache'));
    }

    // REMOVED: testRedisDriverFallsBackToCachePrefixWhenNoSessionPrefix;
    // the native Redis handler uses the required session prefix and never resolves a cache store.

    public function testExplicitSessionConnectionOverridesBothDrivers(): void
    {
        $databaseManager = new SessionManager($this->getContainer([
            'session.driver' => 'database',
            'session.connection' => 'custom-session',
            'session.table' => 'sessions',
            'session.lifetime' => 120,
            'session.cookie' => 'session',
            'session.encrypt' => false,
            'session.serialization' => 'php',
        ]));

        $databaseStore = $databaseManager->driver();

        $this->assertSame(
            'custom-session',
            $this->databaseConnectionFromHandler($this->handlerFromStore($databaseStore))
        );

        $container = $this->getContainer([
            'session.driver' => 'redis',
            'session.connection' => 'custom-session',
            'session.lifetime' => 120,
            'session.cookie' => 'session',
            'session.encrypt' => false,
            'session.serialization' => 'php',
            'session.prefix' => 'application_session:',
        ]);
        $redis = Double::for(RedisFactory::class)->strict();
        $container->instance(RedisFactory::class, $redis);

        $redisSessionStore = (new SessionManager($container))->driver();
        $handler = $this->handlerFromStore($redisSessionStore);

        $this->assertInstanceOf(RedisSessionHandler::class, $handler);
        $this->assertSame($redis, $this->propertyFromObject($handler, 'redis'));
        $this->assertSame('custom-session', $this->propertyFromObject($handler, 'connection'));
        $this->assertSame('application_session:', $this->propertyFromObject($handler, 'prefix'));
    }

    public function testSessionSerializationUsesConfiguredStrategy(): void
    {
        foreach (['json', 'php'] as $serialization) {
            $manager = new SessionManager($this->getContainer([
                'session.driver' => 'array',
                'session.lifetime' => 120,
                'session.cookie' => 'session',
                'session.encrypt' => false,
                'session.serialization' => $serialization,
            ]));

            $this->assertSame($serialization, $this->serializationFromStore($manager->driver()));
        }
    }

    public function testEncryptedSessionSerializationUsesConfiguredStrategy(): void
    {
        $manager = new SessionManager($this->getContainer([
            'session.driver' => 'array',
            'session.lifetime' => 120,
            'session.cookie' => 'session',
            'session.encrypt' => true,
            'session.serialization' => 'json',
        ]));

        $store = $manager->driver();

        $this->assertInstanceOf(EncryptedStore::class, $store);
        $this->assertSame('json', $this->serializationFromStore($store));
    }

    public function testBlockingConfigurationUsesDeclaredValues(): void
    {
        $manager = new SessionManager($this->getContainer([
            'session.driver' => 'array',
            'session.block' => true,
            'session.block_store' => 'locks',
            'session.block_lock_seconds' => 30,
            'session.block_wait_seconds' => 15,
        ]));

        $this->assertTrue($manager->shouldBlock());
        $this->assertSame('locks', $manager->blockDriver());
        $this->assertSame(30, $manager->defaultRouteBlockLockSeconds());
        $this->assertSame(15, $manager->defaultRouteBlockWaitSeconds());
    }

    protected function getContainer(array $config): Container
    {
        $container = new Container;
        $container->instance(ContainerContract::class, $container);
        $container->instance('config', new ConfigRepository($config));
        $container->instance(Encrypter::class, Double::for(Encrypter::class)->strict());
        $container->instance('db', Double::for(ConnectionResolverInterface::class)->strict());

        Container::setInstance($container);

        return $container;
    }

    protected function handlerFromStore(Store $store): object
    {
        $property = new ReflectionProperty($store, 'handler');

        return $property->getValue($store);
    }

    protected function databaseConnectionFromHandler(DatabaseSessionHandler $handler): ?string
    {
        $property = new ReflectionProperty($handler, 'connection');

        return $property->getValue($handler);
    }

    protected function propertyFromObject(object $object, string $property): mixed
    {
        $property = new ReflectionProperty($object, $property);

        return $property->getValue($object);
    }

    protected function serializationFromStore(Store $store): string
    {
        $property = new ReflectionProperty($store, 'serialization');

        return $property->getValue($store);
    }
}

enum SessionDriverName: string
{
    case Array = 'array';
}

enum SessionIntegerIdentifier: int
{
    case Zero = 0;
}
