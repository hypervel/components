<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Console\ShowCommand;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function json_decode;

class DatabaseShowCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = ParallelTesting::tempDir('DatabaseShowCommandTest');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($this->directory);
        $filesystem->ensureDirectoryExists($this->directory);
        $filesystem->put($this->directory . '/writer.sqlite', '');
        $filesystem->put($this->directory . '/reader.sqlite', '');
    }

    protected function tearDown(): void
    {
        try {
            (new Filesystem)->deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @param array<string, bool> $input
     */
    #[TestWith([[]])]
    #[TestWith([['--json' => true]])]
    public function testOnlyTheSafeSettingsOfTheSelectedConnectionAreShown(array $input): void
    {
        $reader = $this->directory . '/reader.sqlite';

        config(['database.connections.primary' => [
            'driver' => 'sqlite',
            'database' => $this->directory . '/writer.sqlite',
            'username' => 'app',
            'password' => 'sentinel-secret',
            'port' => 5432,
            'write' => [],
            'read' => [
                'url' => "sqlite:///{$reader}?token=sentinel-secret",
                'host' => ['reader-one', 'reader-two'],
            ],
        ]]);

        $command = $this->app->make(ShowCommand::class);
        $command->setHypervel($this->app);
        $output = new BufferedOutput;

        // The scoped default names the read role, so the reader's settings are the ones in effect.
        $status = $this->app->make('db')->usingConnection(
            'primary::read',
            static fn (): int => $command->run(new ArrayInput($input), $output),
        );
        $shown = $output->fetch();

        $this->assertSame(0, $status);
        $this->assertStringNotContainsString('sentinel-secret', $shown);
        $this->assertStringContainsString('primary::read', $shown);

        if ($input === []) {
            $this->assertStringContainsString($reader, $shown);
            $this->assertStringContainsString('reader-one, reader-two', $shown);

            return;
        }

        $this->assertSame(
            ['database' => $reader, 'host' => ['reader-one', 'reader-two'], 'port' => 5432, 'username' => 'app'],
            json_decode($shown, true, flags: JSON_THROW_ON_ERROR)['platform']['config'],
        );
    }
}
