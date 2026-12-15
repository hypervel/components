<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Auth\Authenticatable;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Concerns\HasTenantAccessGrants;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantDomainManager;
use Hypervel\Testing\ParallelTesting;
use RuntimeException;
use Throwable;

use function file_get_contents;
use function file_put_contents;
use function glob;

class InstallCommandTest extends TestCase
{
    private string $envDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->envDirectory = ParallelTesting::tempDir('TenancyInstallCommandTest');
        $files = new Filesystem;
        $files->deleteDirectory($this->envDirectory);
        $files->makeDirectory($this->envDirectory, 0755, true);
        file_put_contents($this->envDirectory . '/.env', "APP_NAME=Hypervel\n");
        $this->app->useEnvironmentPath($this->envDirectory);
    }

    /**
     * Remove every resource published by the installer and the temporary environment directory.
     */
    protected function tearDown(): void
    {
        $exception = null;
        $files = new Filesystem;

        foreach ($this->publishedFiles() as $file) {
            try {
                if ($files->isFile($file) && ! $files->delete($file)) {
                    throw new RuntimeException(
                        "Unable to delete owned tenancy install test file [{$file}].",
                    );
                }
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }
        }

        try {
            $files->deleteDirectory($this->envDirectory);
        } catch (Throwable $throwable) {
            $exception ??= $throwable;
        }

        try {
            parent::tearDown();
        } catch (Throwable $throwable) {
            $exception ??= $throwable;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Assert unattended install publishes defaults, writes env variables without overwriting, and prints current wiring.
     */
    public function testPublishesDefaultResourcesAndPrintsCurrentWiring(): void
    {
        $this->artisan('tenancy:install', ['--no-interaction' => true])
            ->expectsOutputToContain('Tenancy resources installed successfully.')
            ->expectsOutputToContain('HasTenantAccessGrants')
            ->expectsOutputToContain('tenancy.schema.global_tables')
            ->expectsOutputToContain('backfill tenant_access_grants')
            ->expectsOutputToContain('Integer user primary keys need no ID configuration')
            ->expectsOutputToContain('queue:work tenancy-data --queue=tenancy-data')
            ->expectsOutputToContain('publish the [tenancy-sanctum-migrations] tag')
            ->expectsOutputToContain('publish the [tenancy-saloon-migrations] tag instead of running make:oauth-accounts-table')
            ->expectsOutputToContain('package handoff.php routes')
            ->expectsOutputToContain('impersonation.php routes')
            ->assertSuccessful();

        $envContents = (string) file_get_contents($this->app->environmentFilePath());
        $this->assertStringContainsString('TENANCY_APP_RESOLVER=domain', $envContents);
        $this->assertStringContainsString('TENANCY_URL_ORIGIN_ROLE=app', $envContents);
        $this->assertStringNotContainsString('TENANCY_PLATFORM_BASE_DOMAIN=', $envContents);

        $this->assertFileExists(config_path('tenancy.php'));
        $this->assertSame([], $this->publishedAccessGrantMigrations());
        $this->assertSame([], $this->publishedNotificationMigrations());
        $this->assertSame([], glob(database_path(
            'migrations/*_create_tenant_bound_personal_access_tokens_table.php',
        )));

        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('tenant_access_grants'));
        $this->assertFalse(Schema::hasTable('notifications'));
        $this->artisan('make:notifications-table')->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('vendor:publish', ['--tag' => 'tenancy-notification-migrations'])->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('notifications', 'tenant_id'));
    }

    /**
     * Assert interactive prompts configure path tenancy and tenant-owned user guidance.
     */
    public function testInteractivePromptsConfigurePathTenancyAndTenantOwnedUsers(): void
    {
        $this->artisan('tenancy:install')
            ->expectsQuestion('How should tenants be resolved for the app surface?', 'path')
            ->expectsQuestion('How are users owned in your application?', 'tenant-owned')
            ->expectsOutputToContain('Tenancy resources installed successfully.')
            ->expectsOutputToContain("tenantUnique('email')")
            ->expectsOutputToContain('add a new migration that adds nullable tenant_id')
            ->expectsOutputToContain("'store' => 'tenant'")
            ->expectsOutputToContain("'throttle'")
            ->expectsOutputToContain('tenant-cors.php routes')
            ->assertSuccessful();

        $envContents = (string) file_get_contents($this->app->environmentFilePath());
        $this->assertStringContainsString('TENANCY_APP_RESOLVER=path', $envContents);
        $this->assertStringContainsString('TENANCY_URL_ORIGIN_ROLE=null', $envContents);
    }

    /**
     * Assert explicit domain option normalizes the domain and repeated installs never overwrite existing env values.
     */
    public function testNormalizesBaseDomainAndDoesNotOverwriteExistingEnvValuesOrRepublishMigrations(): void
    {
        $this->artisan('tenancy:install', [
            '--resolver' => 'domain',
            '--domain' => 'App.Example.COM',
            '--users' => 'shared',
        ])->assertSuccessful();

        $envContents = (string) file_get_contents($this->app->environmentFilePath());
        $this->assertStringContainsString('TENANCY_APP_RESOLVER=domain', $envContents);
        $this->assertStringContainsString('TENANCY_URL_ORIGIN_ROLE=app', $envContents);
        $this->assertStringContainsString('TENANCY_PLATFORM_BASE_DOMAIN="app.example.com"', $envContents);

        // Re-running with different flags preserves existing .env entries (overwrite: false).
        $this->artisan('tenancy:install', [
            '--resolver' => 'path',
            '--users' => 'tenant-owned',
        ])->assertSuccessful();

        $afterSecondRun = (string) file_get_contents($this->app->environmentFilePath());
        $this->assertStringContainsString('TENANCY_APP_RESOLVER=domain', $afterSecondRun);
        $this->assertStringContainsString('TENANCY_URL_ORIGIN_ROLE=app', $afterSecondRun);
        $this->assertStringContainsString('TENANCY_PLATFORM_BASE_DOMAIN="app.example.com"', $afterSecondRun);
        $this->assertSame([], $this->publishedAccessGrantMigrations());
        $this->assertSame([], $this->publishedNotificationMigrations());

        // Passing an explicit empty --domain='' skips the interactive domain prompt.
        $this->artisan('tenancy:install', [
            '--resolver' => 'domain',
            '--domain' => '',
            '--users' => 'shared',
        ])->assertSuccessful();
    }

    /**
     * Assert invalid option combinations fail before publishing or modifying .env.
     */
    public function testRejectsInvalidOptionsAndThrowsWhenEnvFileIsMissing(): void
    {
        $this->artisan('tenancy:install', ['--resolver' => 'header'])
            ->expectsOutputToContain('Invalid --resolver [header]')
            ->assertFailed();

        $this->artisan('tenancy:install', ['--resolver' => 'Domain'])
            ->expectsOutputToContain('Invalid --resolver [Domain]')
            ->assertFailed();

        $this->artisan('tenancy:install', ['--resolver' => 'path', '--domain' => 'app.example.com'])
            ->expectsOutputToContain('--domain option cannot be used with path tenancy')
            ->assertFailed();

        $this->artisan('tenancy:install', ['--resolver' => 'domain', '--domain' => 'not a valid domain'])
            ->expectsOutputToContain('Invalid --domain')
            ->assertFailed();

        $this->artisan('tenancy:install', ['--resolver' => 'domain', '--users' => 'custom'])
            ->expectsOutputToContain('Invalid --users [custom]')
            ->assertFailed();

        $this->assertFileDoesNotExist(config_path('tenancy.php'));

        (new Filesystem)->delete($this->app->environmentFilePath());

        $this->assertThrows(
            fn () => $this->artisan('tenancy:install', ['--no-interaction' => true])->run(),
            RuntimeException::class,
            'does not exist',
        );
        $this->assertFileDoesNotExist(config_path('tenancy.php'));
    }

    /**
     * Assert a fresh install supports real migrations, domain resolution, schema check, and tenant access enforcement.
     */
    public function testFreshInstallSupportsEndToEndTenantResolutionAndAccessEnforcement(): void
    {
        $this->artisan('tenancy:install', [
            '--resolver' => 'domain',
            '--domain' => 'app.example.com',
            '--users' => 'shared',
        ])->assertSuccessful();

        $this->artisan('migrate')->assertSuccessful();

        Schema::create('install_test_users', static function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->timestamps();
        });

        try {
            config()->set([
                'tenancy.domains.platform_domains' => [
                    'app' => [
                        'base_domain' => 'app.example.com',
                        'role' => 'app',
                        'primary' => true,
                    ],
                ],
                'tenancy.schema.global_tables' => ['install_test_users'],
            ]);

            $this->artisan('tenancy:schema:check')->assertSuccessful();

            $acme = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'status' => TenantStatus::Active]);
            $beta = Tenant::create(['name' => 'Beta', 'slug' => 'beta', 'status' => TenantStatus::Active]);

            $domains = $this->app->make(TenantDomainManager::class);
            $domains->addPlatform($acme, 'app', 'acme');
            $domains->addPlatform($beta, 'app', 'beta');

            $alice = InstallTestUser::create(['email' => 'alice@example.com']);
            $alice->grantTenantAccess($acme);

            Route::middleware(['tenancy.resolve', 'tenancy.require', 'tenancy.access'])
                ->get('/install-e2e-dashboard', static fn (TenancyManager $tenancy): string => $tenancy->tenantOrFail()->slug);

            $this->actingAs($alice)
                ->get('http://acme.app.example.com/install-e2e-dashboard')
                ->assertOk()
                ->assertSee('acme');

            $this->actingAs($alice)
                ->get('http://beta.app.example.com/install-e2e-dashboard')
                ->assertNotFound();
        } finally {
            Schema::dropIfExists('install_test_users');
        }
    }

    /**
     * Get published access-grant migrations.
     *
     * @return list<string>
     */
    protected function publishedAccessGrantMigrations(): array
    {
        return glob(database_path(
            'migrations/*_create_tenant_access_grants_table.php',
        )) ?: [];
    }

    /**
     * Get published notification migrations.
     *
     * @return list<string>
     */
    protected function publishedNotificationMigrations(): array
    {
        return glob(database_path(
            'migrations/*_add_tenant_id_to_notifications_table.php',
        )) ?: [];
    }

    /**
     * Get files published by the installer.
     *
     * @return list<string>
     */
    protected function publishedFiles(): array
    {
        return [
            config_path('tenancy.php'),
            ...$this->publishedAccessGrantMigrations(),
            ...$this->publishedNotificationMigrations(),
            ...glob(database_path('migrations/*_create_notifications_table.php')),
        ];
    }
}

class InstallTestUser extends Model implements AuthenticatableContract, HasTenantAccess
{
    use Authenticatable;
    use HasTenantAccessGrants;

    protected ?string $table = 'install_test_users';

    protected array $fillable = ['email'];
}
