<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Databases;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Testbench\Fixtures\InteractsWithParallelTestingEnvironment;
use Override;
use PHPUnit\Framework\Attributes\Test;

class ParallelTestingDatabaseWithoutParallelTestingTest extends TestCase
{
    use InteractsWithParallelTestingEnvironment;

    #[Override]
    protected function setUp(): void
    {
        $this->setParallelEnvironmentVariables(['TEST_TOKEN' => null]);

        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->restoreParallelEnvironmentVariables();
        }
    }

    #[Override]
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('database.connections.file', [
            'driver' => 'sqlite',
            'database' => '/path/to/database.sqlite',
            'prefix' => '',
        ]);

        $this->usesParallelTestingDatabase($app, 'file');
    }

    #[Test]
    public function itKeepsTheDatabaseWhenNotRunningInParallel(): void
    {
        $this->assertSame('/path/to/database.sqlite', config('database.connections.file.database'));
    }
}
