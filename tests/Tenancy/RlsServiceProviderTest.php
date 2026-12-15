<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\SessionConfigurator;
use Hypervel\Support\Facades\DB;
use Hypervel\Tenancy\Database\Rls\RlsManager;
use Hypervel\Tenancy\Database\Rls\RlsSessionConfigurator;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;

class RlsServiceProviderTest extends TestCase
{
    /**
     * Configure enabled PostgreSQL RLS without opening a database connection.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'database.default' => 'rls-runtime',
            'database.connections.rls-runtime' => [
                'driver' => 'pgsql',
            ],
            'database.connections.rls-management' => [
                'driver' => 'pgsql',
            ],
            'tenancy.rls.enabled' => true,
            'tenancy.rls.additional_connections' => [],
            'tenancy.rls.management_connection' => 'rls-management',
            'tenancy.rls.owner_role' => 'tenancy_owner',
        ]);
    }

    /**
     * Assert enabled RLS registers one physical-session configurator.
     */
    public function testRegistersTheRlsSessionConfigurator(): void
    {
        $configurators = InspectableRlsConnection::sessionConfigurators();

        $this->assertCount(1, $configurators);
        $this->assertInstanceOf(
            RlsSessionConfigurator::class,
            $configurators[0],
        );
    }

    public function testRequiresOnlyAdditionalActiveRuntimeConnectionsToBeListed(): void
    {
        $rls = $this->app->make(RlsManager::class);
        config(['tenancy.rls.enabled' => false]);
        $rls->ensureAppliesToConnection('dedicated', 'example');

        config(['tenancy.rls.enabled' => true, 'tenancy.rls.additional_connections' => ['dedicated']]);
        $rls->ensureAppliesToConnection(null, 'example');
        $rls->ensureAppliesToConnection('rls-runtime', 'example');
        $rls->ensureAppliesToConnection('dedicated', 'example');
        DB::usingConnection('rls-management', static function () use ($rls): void {
            $rls->ensureAppliesToConnection('rls-runtime', 'example');
        });

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('the example database connection [unlisted] must be listed');
        $rls->ensureAppliesToConnection('unlisted', 'example');
    }
}

class InspectableRlsConnection extends PostgresConnection
{
    /**
     * Return the registered physical-session configurators.
     *
     * @return list<SessionConfigurator>
     */
    public static function sessionConfigurators(): array
    {
        return static::$sessionConfigurators;
    }
}
