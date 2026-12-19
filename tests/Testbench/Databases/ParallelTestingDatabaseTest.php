<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Testbench\Fixtures\InteractsWithParallelTestingEnvironment;
use Override;
use PHPUnit\Framework\Attributes\Test;

class ParallelTestingDatabaseTest extends TestCase
{
    use InteractsWithParallelTestingEnvironment;

    #[Override]
    protected function setUp(): void
    {
        $this->setUpParallelTestingSqliteFile('ParallelTestingDatabaseTest');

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
        $app->make('config')->set('database.connections.file', [
            'driver' => 'sqlite',
            'database' => $this->databasePath,
            'prefix' => '',
        ]);

        $this->usesParallelTestingDatabase($app, 'file');
        $this->usesParallelTestingDatabase($app, 'testing');
    }

    #[Test]
    public function itUsesADatabaseForEachParallelTestingProcess(): void
    {
        $this->assertSame("{$this->databasePath}_test_9999", config('database.connections.file.database'));
        $this->assertFileExists("{$this->databasePath}_test_9999");

        Schema::connection('file')->create('users', static function (Blueprint $table): void {
            $table->id();
        });

        $this->assertTrue(Schema::connection('file')->hasTable('users'));
    }

    #[Test]
    public function itOnlyRecreatesTheDatabaseOnceForEachParallelTestingProcess(): void
    {
        Schema::connection('file')->create('users', static function (Blueprint $table): void {
            $table->id();
        });

        $this->refreshApplication();

        $this->assertSame("{$this->databasePath}_test_9999", config('database.connections.file.database'));
        $this->assertTrue(Schema::connection('file')->hasTable('users'));
    }

    #[Test]
    public function itIgnoresInMemoryDatabases(): void
    {
        $this->assertSame(':memory:', config('database.connections.testing.database'));
    }
}
