<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Facades\Schema;
use RuntimeException;
use Throwable;

use function array_map;
use function glob;
use function implode;

class InstallCommandTest extends TestCase
{
    /**
     * Remove every resource published by the installer.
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
            parent::tearDown();
        } catch (Throwable $throwable) {
            $exception ??= $throwable;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Assert the installer publishes only the default tenancy resources.
     */
    public function testPublishesDefaultResourcesAndPrintsCurrentWiring(): void
    {
        $this->artisan('tenancy:install')
            ->expectsOutputToContain(
                'Tenancy resources installed successfully.',
            )
            ->expectsOutputToContain(
                'publish the [tenancy-sanctum-migrations] tag',
            )
            ->expectsOutputToContain(
                'publish the [tenancy-saloon-migrations] tag instead of running make:oauth-accounts-table',
            )
            ->expectsOutputToContain(
                'visibility timeout, and retry attempts',
            )
            ->expectsOutputToContain(
                'package handoff.php routes',
            )
            ->expectsOutputToContain(
                'package impersonation.php routes',
            )
            ->assertSuccessful();

        $this->assertFileExists(config_path('tenancy.php'));
        $this->assertSinglePublishedMigration(
            'access-grant',
            $this->publishedAccessGrantMigrations(),
        );
        $this->assertSame([], $this->publishedNotificationMigrations());
        $this->assertSame([], glob(database_path(
            'migrations/*_create_tenant_bound_personal_access_tokens_table.php',
        )));

        $this->artisan('migrate')->assertSuccessful();
        $this->assertFalse(Schema::hasTable('notifications'));
        $this->artisan('make:notifications-table')->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('vendor:publish', ['--tag' => 'tenancy-notification-migrations'])->assertSuccessful();
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasColumn('notifications', 'tenant_id'));
    }

    /**
     * Assert the installer does not republish existing migrations.
     */
    public function testDoesNotRepublishExistingMigrations(): void
    {
        $this->artisan('tenancy:install')->assertSuccessful();
        $this->artisan('tenancy:install')->assertSuccessful();

        $this->assertSinglePublishedMigration(
            'access-grant',
            $this->publishedAccessGrantMigrations(),
        );
        $this->assertSame([], $this->publishedNotificationMigrations());
    }

    /**
     * Assert a single migration was published and report every conflicting filename.
     *
     * @param list<string> $migrations
     */
    protected function assertSinglePublishedMigration(string $type, array $migrations): void
    {
        $filenames = array_map(basename(...), $migrations);

        $this->assertCount(
            1,
            $migrations,
            "Expected one published {$type} migration; found ["
                . implode(', ', $filenames)
                . '].',
        );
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
