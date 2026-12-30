<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use Hypervel\Tests\Tenancy\TestCase;

use function dirname;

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
        SchemaBuilder::morphUsingUuids();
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
                'path' => $app->storagePath('framework/cache/data/passport-tenancy'),
            ],
        ]);
    }

    /**
     * Load Passport's conditional migrations.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__, 3) . '/src/passport/database/migrations');
    }

    /**
     * Create the application's global user table.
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
    }

    /**
     * Remove credential cache entries created by the test.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->app->make('files')->deleteDirectory($this->app->storagePath('framework/cache/data/passport-tenancy'));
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
