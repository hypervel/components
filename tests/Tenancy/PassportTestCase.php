<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tests\Tenancy\Fixtures\Passport\AuthCode;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Client;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Consent;
use Hypervel\Tests\Tenancy\Fixtures\Passport\DeviceCode;
use Hypervel\Tests\Tenancy\Fixtures\Passport\RefreshToken;
use Hypervel\Tests\Tenancy\Fixtures\Passport\RefreshTokenFamily;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Token;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User;

abstract class PassportTestCase extends TestCase
{
    use RefreshDatabase;

    /** @var null|array{private: string, public: string} */
    protected static ?array $keys = null;

    /**
     * Register the real Passport services alongside tenancy.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), PassportServiceProvider::class];
    }

    /**
     * Configure tenant-owned credentials and a shared authorization server.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $keys = self::$keys ??= (new KeyGenerator)->generate(2048);
        $app->make('config')->set([
            'database.default' => 'testing',
            'database.connections.testing.foreign_key_constraints' => true,
            'auth.providers.users.model' => User::class,
            'passport.cache.enabled' => true,
            'passport.cache.store' => 'file',
            'passport.private_key' => $keys['private'],
            'passport.public_key' => $keys['public'],
            'cache.stores.file' => [
                'driver' => 'file',
                'path' => $app->storagePath('framework/cache/data'),
            ],
        ]);
        Passport::useClientModel(Client::class);
        Passport::useTokenModel(Token::class);
        Passport::useAuthCodeModel(AuthCode::class);
        Passport::useDeviceCodeModel(DeviceCode::class);
        Passport::useRefreshTokenModel(RefreshToken::class);
        Passport::useRefreshTokenFamilyModel(RefreshTokenFamily::class);
        Passport::useConsentModel(Consent::class);
    }

    /**
     * Load the replacement credential schema.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom($this->app->make(PassportIntegration::class)->migrationPaths());
    }

    /**
     * Create the application's global user and access-grant tables.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        $migration = require __DIR__ . '/../../src/tenancy/database/publish/2026_07_23_000500_create_tenant_access_grants_table.php';
        $migration->up();
    }

    /**
     * Remove credential cache entries created by the test.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->app->make(CacheFactory::class)->store('file')->flush();
    }

    /**
     * Create a tenant with the requested lifecycle state.
     */
    protected function tenant(string $slug, TenantStatus $status = TenantStatus::Active): Tenant
    {
        return Tenant::create([
            'name' => $slug,
            'slug' => $slug,
            'status' => $status,
            'settings' => [],
        ]);
    }
}
