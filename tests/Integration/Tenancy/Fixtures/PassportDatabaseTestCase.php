<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Tenancy\Fixtures;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tests\Tenancy\Fixtures\Passport\AuthCode;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Client;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Consent;
use Hypervel\Tests\Tenancy\Fixtures\Passport\DeviceCode;
use Hypervel\Tests\Tenancy\Fixtures\Passport\PushedAuthorizationRequest;
use Hypervel\Tests\Tenancy\Fixtures\Passport\RefreshToken;
use Hypervel\Tests\Tenancy\Fixtures\Passport\RefreshTokenFamily;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SharedClient;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SigningKey;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Token;
use Hypervel\Tests\Tenancy\TestCase;

use function array_reverse;
use function array_values;
use function basename;
use function bin2hex;
use function dirname;
use function glob;
use function Hypervel\Filesystem\glob_quote;
use function ksort;
use function random_bytes;

abstract class PassportDatabaseTestCase extends TestCase
{
    /** @var list<Migration> */
    protected array $migrations = [];

    /**
     * Register Passport for replacement migration selection.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), PassportServiceProvider::class];
    }

    /**
     * Isolate migration tables on each configured database engine.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $shared = $this->providedData()[0] ?? false;
        $config = $app->make('config');
        $connection = $config->string('database.default');
        $configuration = $config->array("database.connections.{$connection}");
        $configuration['prefix'] = 'p_' . bin2hex(random_bytes(3)) . '_';
        $configuration['prefix_indexes'] = true;
        $configuration['foreign_key_constraints'] = true;
        $config->set([
            'database.default' => 'passport-test',
            'database.connections.passport-test' => $configuration,
            'passport.tenancy.clients' => $shared ? 'shared' : 'tenant',
            'passport.tenancy.servers' => $shared ? 'shared' : 'tenant',
            'passport.key_store' => 'database',
            'cache.default' => 'file',
        ]);
        $app->booting(fn () => $app->singleton('db.resolver', ConnectionResolver::class));
        Passport::useClientModel($shared ? SharedClient::class : Client::class);
        Passport::useTokenModel(Token::class);
        Passport::useAuthCodeModel(AuthCode::class);
        Passport::useDeviceCodeModel(DeviceCode::class);
        Passport::useRefreshTokenModel(RefreshToken::class);
        Passport::useRefreshTokenFamilyModel(RefreshTokenFamily::class);
        Passport::useConsentModel(Consent::class);
        if (! $shared) {
            Passport::useSigningKeyModel(SigningKey::class);
            Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);
        }
    }

    /**
     * Create only the tenant root and selected OAuth migration set.
     */
    protected function setUpInCoroutine(): void
    {
        $paths = [dirname(__DIR__, 4) . '/src/tenancy/database/migrations/0000_00_00_000000_create_tenants_table.php'];
        $passportPaths = [];
        foreach (glob(glob_quote(dirname(__DIR__, 4) . '/src/passport/database/migrations') . '/*.php') as $path) {
            $passportPaths[basename($path)] = $path;
        }
        ksort($passportPaths);
        foreach ([...$paths, ...array_values($passportPaths)] as $path) {
            /** @var Migration $migration */
            $migration = require $path;

            if (! $migration->shouldRun()) {
                continue;
            }

            $this->migrations[] = $migration;
            $migration->up();
        }
    }

    /**
     * Remove test-owned tables in reverse dependency order.
     */
    protected function tearDownInCoroutine(): void
    {
        foreach (array_reverse($this->migrations) as $migration) {
            $migration->down();
        }
    }
}
