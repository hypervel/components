<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Database\Connection;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PDOStatement;
use RuntimeException;

use function restore_error_handler;
use function set_error_handler;

class RlsSessionConfiguratorTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert unrelated database connections are ignored without reading tenancy state.
     */
    public function testStateIgnoresOtherConnections(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('isBypassed')->never();
        $tenancy->expects('tenantKey')->never();
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')
            ->returns('management');

        $this->assertNull(
            $this->configurator($tenancy)->state($connection),
        );
    }

    public function testStateIgnoresUnnamedConnections(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('isBypassed')->never();
        $tenancy->expects('tenantKey')->never();
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')
            ->returns(null);
        $deprecations = [];
        set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, E_DEPRECATED);

        try {
            $state = $this->configurator($tenancy)->state($connection);
        } finally {
            restore_error_handler();
        }

        $this->assertNull($state);
        $this->assertSame([], $deprecations);
    }

    /**
     * Assert configured additions do not include unrelated connections.
     */
    public function testStateIgnoresUnlistedConnectionsWithConfiguredAdditions(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('isBypassed')->never();
        $tenancy->expects('tenantKey')->never();
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')
            ->returns('management');

        $this->assertNull(
            $this->configurator($tenancy, ['reporting'])->state($connection),
        );
    }

    /**
     * Assert the runtime connection always receives an explicit complete state.
     */
    public function testStateIncludesBypassAndTenantContext(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('isBypassed')
            ->returns(false);
        $tenancy->expects('tenantKey')
            ->returns('0198f848-eac7-7ca4-88f8-a4ec57724d11');
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')
            ->returns('pgsql');

        $this->assertSame(
            '0|0198f848-eac7-7ca4-88f8-a4ec57724d11',
            $this->configurator($tenancy)->state($connection),
        );
    }

    /**
     * Assert an additional runtime connection receives the same complete state.
     */
    public function testStateIncludesAdditionalRuntimeConnections(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('isBypassed')
            ->returns(true);
        $tenancy->expects('tenantKey')
            ->returns(null);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')
            ->returns('reporting');

        $this->assertSame(
            '1|',
            $this->configurator($tenancy, ['reporting'])->state($connection),
        );
    }

    /**
     * Assert missing tenant context clears the tenant session setting.
     */
    public function testStateRepresentsMissingTenantContext(): void
    {
        $tenancy = Double::for(TenancyManager::class)->strict();
        $tenancy->expects('isBypassed')
            ->returns(false);
        $tenancy->expects('tenantKey')
            ->returns(null);
        $connection = Double::for(Connection::class)->strict();
        $connection->expects('getName')
            ->returns('pgsql');

        $this->assertSame(
            '0|',
            $this->configurator($tenancy)->state($connection),
        );
    }

    /**
     * Assert both PostgreSQL settings are applied in one prepared statement.
     */
    public function testApplySetsBothSessionValues(): void
    {
        $statement = Double::for(PDOStatement::class)->strict();
        $statement->expects('execute')
            ->with([
                'app.current_tenant',
                '0198f848-eac7-7ca4-88f8-a4ec57724d11',
                'app.tenant_bypass',
                'true',
            ])
            ->returns(true);
        $statement->expects('closeCursor')
            ->returns(true);
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')
            ->with(
                'select set_config(?, ?, false), set_config(?, ?, false)',
            )
            ->returns($statement);

        $this->configurator(Double::for(TenancyManager::class)->strict())->apply(
            $pdo,
            '1|0198f848-eac7-7ca4-88f8-a4ec57724d11',
            Double::for(Connection::class)->strict(),
        );
    }

    /**
     * Assert statement resources close when session configuration fails.
     */
    public function testApplyClosesTheStatementAfterFailure(): void
    {
        $statement = Double::for(PDOStatement::class)->strict();
        $statement->expects('execute')
            ->throws(new RuntimeException('apply failed'));
        $statement->expects('closeCursor')
            ->returns(true);
        $pdo = Double::for(PDO::class)->strict();
        $pdo->expects('prepare')
            ->returns($statement);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('apply failed');

        $this->configurator(Double::for(TenancyManager::class)->strict())->apply(
            $pdo,
            '0|',
            Double::for(Connection::class)->strict(),
        );
    }

    /**
     * Create the RLS session configurator.
     *
     * @param list<string> $additionalConnections
     */
    protected function configurator(
        TenancyManager $tenancy,
        array $additionalConnections = [],
    ): RlsSessionConfigurator {
        return new RlsSessionConfigurator(
            $tenancy,
            new Repository([
                'database' => [
                    'default' => 'pgsql',
                ],
                'tenancy' => [
                    'rls' => [
                        'additional_connections' => $additionalConnections,
                        'tenant_variable' => 'app.current_tenant',
                        'bypass_variable' => 'app.tenant_bypass',
                    ],
                ],
            ]),
        );
    }
}
