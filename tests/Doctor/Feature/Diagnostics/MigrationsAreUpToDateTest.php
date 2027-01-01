<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Migrations\Migrator;
use Hypervel\Doctor\Diagnostics\ApplicationTimezoneIsValid;
use Hypervel\Doctor\Diagnostics\MigrationsAreUpToDate;
use Hypervel\Doctor\Doctor;
use Hypervel\Doctor\EnvironmentMode;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\File;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Doctor\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function touch;

class MigrationsAreUpToDateTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Configure separate application and migration connections.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.default', 'primary');
        $app->make('config')->set('database.connections', [
            'primary' => ['driver' => 'sqlite', 'database' => ':memory:', 'migrations_connection' => 'schema'],
            'schema' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'prior' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
    }

    public function testReportsPendingMigrations(): void
    {
        $root = ParallelTesting::tempDir('DoctorPendingMigrations');
        File::deleteDirectory($root);
        File::makeDirectory($root . '/migrations', 0775, true);

        try {
            $this->app->useDatabasePath($root);
            touch($root . '/migrations/2024_01_01_000000_create_users_table.php');
            $migrator = $this->app->make('migrator');
            $migrator->usingConnection(null, fn () => $migrator->getRepository()->createRepository());

            $result = $this->app->makeTransient(MigrationsAreUpToDate::class)->check();

            $this->assertSame('fail', $result->status->value);
            $this->assertStringContainsString('2024_01_01_000000_create_users_table', $result->details);
            $this->assertSame('Apply pending migrations using `php artisan migrate`?', $result->confirmation);
            $this->assertSame('Run `php artisan migrate` to apply the pending migrations.', $result->remediation);
            $this->assertSame([EnvironmentMode::Local], $result->fixableEnvironments);
            $this->assertTrue($result->fixableIn(EnvironmentMode::Local));
            $this->assertFalse($result->fixableIn(EnvironmentMode::Production));
            $this->assertEquals([Link::docs('migrations', 'running-migrations')], $result->links);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function testDoesNotReportMigrationsFromALookalikeDatabaseDirectory(): void
    {
        $root = ParallelTesting::tempDir('DoctorMigrationPaths');
        File::deleteDirectory($root);

        try {
            File::ensureDirectoryExists($root . '/database a/migrations');
            touch($root . '/database a/migrations/2024_01_01_000000_other_project.php');
            $this->app->useDatabasePath($root . '/database [a]');

            $this->assertSame('The application does not have migration files.', $this->app->makeTransient(MigrationsAreUpToDate::class)->check()->summary);
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function testOffersToCreateTheMigrationRepositoryLocally(): void
    {
        $migrator = Double::for(Migrator::class)->strict();
        $migrator->expects('paths')->returns([]);
        $migrator->expects('getMigrationFiles')->resolves(static fn (array $paths): array => [
            '2024_01_01_000000_create_users_table' => $paths[0] . '/2024_01_01_000000_create_users_table.php',
        ]);
        $migrator->expects('usingConnection')->resolves(static fn (?string $name, callable $callback): mixed => $callback());
        $migrator->expects('repositoryExists')->returns(false);
        $this->app->instance('migrator', $migrator);

        $result = $this->app->makeTransient(MigrationsAreUpToDate::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('Create the migrations table and apply pending migrations using `php artisan migrate`?', $result->confirmation);
        $this->assertSame([EnvironmentMode::Local], $result->fixableEnvironments);
    }

    public function testAppliesPendingMigrationsWhenFixed(): void
    {
        $root = ParallelTesting::tempDir('DoctorMigrationRepair');
        File::deleteDirectory($root);
        File::makeDirectory($root . '/migrations', 0775, true);
        File::makeDirectory($root . '/package', 0775, true);

        try {
            $this->app->useDatabasePath($root);
            $this->app->make('migrator')->path($root . '/package');
            File::put($root . '/package/2024_01_01_000000_create_doctor_entries_table.php', <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::create('doctor_entries', function (Blueprint $table): void {
                            $table->id();
                        });
                    }
                };
                PHP);

            $diagnostic = $this->app->makeTransient(MigrationsAreUpToDate::class);
            $fix = $diagnostic->fix($diagnostic->check());

            $this->assertSame('pass', $fix->status->value);
            $this->assertSame('migrations-are-up-to-date.fix.migrated', $fix->code);
            $this->assertSame('Database migrations were applied.', $fix->summary);
            $this->assertTrue(DB::connection('schema')->getSchemaBuilder()->hasTable('doctor_entries'));
            $this->assertFalse(DB::connection('primary')->getSchemaBuilder()->hasTable('doctor_entries'));
            $this->assertSame('pass', $diagnostic->check()->status->value);
        } finally {
            File::deleteDirectory($root);
        }
    }

    #[DataProvider('migrationFailures')]
    public function testReportsWhenPendingMigrationsCannotBeApplied(?string $exceptionClass): void
    {
        $kernel = Double::for(Kernel::class)->strict();
        Artisan::swap($kernel);
        $command = $kernel->expects('call')->with('migrate', ['--no-interaction' => true]);

        if ($exceptionClass !== null) {
            $exception = new $exceptionClass('Database connection refused.');
            $command->throws($exception);

            if ($exception instanceof CanceledException) {
                $this->expectExceptionObject($exception);
            }
        } else {
            $command->returns(1);
            $kernel->expects('output')->returns('Database connection refused.');
        }

        $fix = $this->app->makeTransient(MigrationsAreUpToDate::class)->fix(DiagnosticResult::fail('pending'));

        $this->assertSame('fail', $fix->status->value);
        $this->assertSame('migrations-are-up-to-date.fix.migration-failed', $fix->code);
        $this->assertSame('Database migrations could not be applied.', $fix->summary);
        $this->assertStringContainsString('Database connection refused.', $fix->details);
    }

    /**
     * Provide command failure and cancellation paths.
     */
    public static function migrationFailures(): array
    {
        return [
            'nonzero exit' => [null],
            'exception' => [RuntimeException::class],
            'cancellation' => [CanceledException::class],
        ];
    }

    public function testReportsInvalidMigrationSettingsOnlyWhenChecked(): void
    {
        config(['database.migrations.table' => null]);
        $doctor = $this->app->make(Doctor::class);

        $this->assertCount(1, $doctor->only(ApplicationTimezoneIsValid::class)->run()->diagnostics());
        $this->assertSame(
            'migrations-are-up-to-date.inspection-failed',
            $doctor->only(MigrationsAreUpToDate::class)->run()->diagnostics()[0]->result->code,
        );
    }

    public function testUsesMigrationConnectionAndRegisteredPathsWithoutChangingAmbientState(): void
    {
        $root = ParallelTesting::tempDir('DoctorMigrations');
        File::deleteDirectory($root);
        File::makeDirectory($root . '/migrations', 0775, true);
        File::makeDirectory($root . '/package', 0775, true);

        try {
            $this->app->useDatabasePath($root);
            touch($root . '/migrations/2024_01_01_000000_application.php');
            touch($root . '/package/2024_01_01_000001_package.php');
            $migrator = $this->app->make('migrator');
            $migrator->path($root . '/package');
            $repository = $migrator->getRepository();
            $repository->setSource('schema');
            $repository->createRepository();
            $repository->log('2024_01_01_000000_application', 1);
            $repository->log('2024_01_01_000001_package', 1);
            touch($root . '/package/2024_01_01_000003_excluded.php');
            touch($root . '/package/2024_01_01_000004_excluded_by_filename.php');
            Migrator::withoutMigrations([
                '2024_01_01_000003_excluded',
                '2024_01_01_000004_excluded_by_filename.php',
            ]);
            $migrator->setConnection('prior');
            DB::setDefaultConnection('primary');

            $diagnostic = $this->app->makeTransient(MigrationsAreUpToDate::class);
            $this->assertSame('migrations-are-up-to-date.current', $diagnostic->check()->code);
            touch($root . '/package/2024_01_01_000002_pending.php');
            $details = $diagnostic->check()->details;
            $this->assertStringContainsString('2024_01_01_000002_pending', $details);
            $this->assertStringNotContainsString('excluded', $details);
            $this->assertSame('primary', DB::getDefaultConnection());
            $this->assertSame('prior', $migrator->getConnection());
            $this->assertSame('prior', $repository->getConnection()->getName());
        } finally {
            File::deleteDirectory($root);
        }
    }
}
