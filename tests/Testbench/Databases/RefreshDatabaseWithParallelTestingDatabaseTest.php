<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\ResetRefreshDatabaseState;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Testbench\Fixtures\InteractsWithParallelTestingEnvironment;
use Override;
use PHPUnit\Framework\Attributes\Test;

use function Hypervel\Testbench\workbench_path;

#[ResetRefreshDatabaseState]
class RefreshDatabaseWithParallelTestingDatabaseTest extends TestCase
{
    use InteractsWithParallelTestingEnvironment;
    use RefreshDatabase;

    #[Override]
    protected function setUp(): void
    {
        $this->setUpParallelTestingSqliteFile('RefreshDatabaseWithParallelTestingDatabaseTest');

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownParallelTestingSqliteFile();
        }
    }

    #[Override]
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $config = $app->make('config');
        $config->set('database.default', 'file');
        $config->set('database.connections.file', [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ]);

        $this->usesParallelTestingDatabase($app);
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(workbench_path('database/migrations'));
    }

    #[Test]
    public function itIsolatesAReplacementDefaultDatabaseUnderRefreshDatabase(): void
    {
        $workerPath = "{$this->databasePath}_test_9999";

        $this->assertSame($workerPath, config('database.connections.file.database'));
        $this->assertFileExists($workerPath);
        $this->assertSame('crynobone@gmail.com', DB::connection('file')->table('testbench_users')->value('email'));

        // Re-invoking on the already-suffixed worker database must preserve it without dropping tables.
        $this->usesParallelTestingDatabase($this->app);

        $this->assertTrue(Schema::connection('file')->hasTable('testbench_users'));

        config(['database.connections.original' => [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ]]);

        $this->assertFalse(Schema::connection('original')->hasTable('testbench_users'));
    }
}
