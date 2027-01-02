<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Database\ConnectionScope;
use Hypervel\Database\Connectors\ConnectionFactory;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Engine\Coroutine;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

/**
 * Regression tests for DatabaseManager::setDefaultConnection() using
 * CoroutineContext instead of mutating config. The companion read path
 * (getDefaultConnection) and coroutine isolation semantics are also
 * verified here since they're meaningless without each other.
 */
class DatabaseManagerSetDefaultConnectionTest extends TestCase
{
    use VerifiesDoubles;

    protected function tearDown(): void
    {
        CoroutineContext::forget(FrameworkCoroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY);
        Container::setInstance(null);

        parent::tearDown();
    }

    public function testSetDefaultConnectionWritesToCoroutineContext(): void
    {
        $manager = $this->makeManager(['default' => 'pgsql']);

        $manager->setDefaultConnection('reporting');

        $this->assertSame(
            'reporting',
            Container::getInstance()->make(ConnectionScope::class)->override(),
            'setDefaultConnection must write to coroutine Context',
        );
    }

    public function testSetDefaultConnectionWithNullClearsContextOverride(): void
    {
        $manager = $this->makeManager(['default' => 'pgsql']);

        $manager->setDefaultConnection('something');

        $manager->setDefaultConnection(null);

        $this->assertNull(
            CoroutineContext::get(FrameworkCoroutine::DATABASE_DEFAULT_CONNECTION_CONTEXT_KEY),
            'setDefaultConnection(null) must forget the Context override',
        );
    }

    public function testSetDefaultConnectionDoesNotMutateConfig(): void
    {
        $config = new Repository(['database' => ['default' => 'pgsql']]);
        $manager = $this->makeManager([], $config);

        $manager->setDefaultConnection('reporting');

        $this->assertSame(
            'pgsql',
            $config->get('database.default'),
            'config("database.default") must be untouched — the override lives in Context only',
        );
    }

    public function testGetDefaultConnectionReturnsContextOverrideWhenSet(): void
    {
        $manager = $this->makeManager(['default' => 'pgsql']);

        $manager->setDefaultConnection('reporting');

        $this->assertSame('reporting', $manager->getDefaultConnection());
    }

    public function testGetDefaultConnectionFallsBackToConfigWhenContextIsCleared(): void
    {
        $manager = $this->makeManager(['default' => 'pgsql']);

        $manager->setDefaultConnection('reporting');
        $manager->setDefaultConnection(null);

        $this->assertSame('pgsql', $manager->getDefaultConnection());
    }

    public function testNamingTheDefaultConnectionThrowsWhenNoneIsConfigured(): void
    {
        $manager = $this->makeManager(['default' => null]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No default database connection is configured.');

        $manager->purge();
    }

    public function testOverrideInOneCoroutineIsNotVisibleInSibling(): void
    {
        $manager = $this->makeManager(['default' => 'pgsql']);

        $observations = [];

        $parent = Coroutine::create(function () use ($manager, &$observations) {
            $manager->setDefaultConnection('reporting');
            $observations['parent'] = $manager->getDefaultConnection();

            // A freshly-spawned sibling coroutine must not see our override
            $sibling = Coroutine::create(function () use ($manager, &$observations) {
                $observations['sibling'] = $manager->getDefaultConnection();
            });
        });

        $this->assertSame('reporting', $observations['parent']);
        $this->assertSame(
            'pgsql',
            $observations['sibling'],
            'Child coroutines must NOT inherit their parent\'s scoped override',
        );
    }

    /**
     * Create a database manager without opening connections.
     */
    protected function makeManager(array $databaseConfig, ?Repository $config = null): DatabaseManager
    {
        $config ??= new Repository(['database' => $databaseConfig]);

        $app = Container::getInstance();
        $app->instance('config', $config);
        $app->instance(PoolManager::class, Double::for(PoolManager::class)->strict());

        $factory = Double::for(ConnectionFactory::class)->strict();

        return new DatabaseManager($app, $factory);
    }
}
