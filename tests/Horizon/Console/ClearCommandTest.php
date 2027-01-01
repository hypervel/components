<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Console;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Foundation\Application;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Horizon\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ClearCommandTest extends TestCase
{
    #[TestWith([['--queue' => ''], 'The --queue option requires a value.'])]
    #[TestWith([['--queue' => null], 'The --queue option requires a value.'])]
    #[TestWith([['connection' => ''], 'The connection argument cannot be blank.'])]
    #[TestWith([['connection' => null], 'The connection argument cannot be blank.'])]
    public function testRejectsABlankSelectionBeforeClearingAQueue(array $arguments, string $message): void
    {
        // A selection that fell back to a default would resolve this connection.
        config(['queue.connections.redis' => ['driver' => 'missing']]);

        $this->artisan('horizon:clear', $arguments + ['--force' => true])
            ->assertOutputContains($message)
            ->assertExitCode(1);
    }

    public function testRejectsABlankConfiguredConnectionInsteadOfClearingTheQueueDefault(): void
    {
        config(['horizon.defaults' => ['supervisor-1' => ['connection' => '']]]);
        $kernel = $this->app->make(ConsoleKernel::class);

        try {
            // Building an application makes it the one the global helpers read. Its connection is
            // usable, so the command fails only by reading the application it runs for.
            (new Application(ParallelTesting::tempDir('HorizonClearCommandTest')))->instance('config', new Repository([
                'horizon' => ['defaults' => ['supervisor-1' => ['connection' => 'redis']]],
            ]));

            $this->assertSame(1, $kernel->call('horizon:clear', ['--force' => true]));
            $this->assertStringContainsString(
                'The configured Horizon connection and its queue must not be blank.',
                $kernel->output(),
            );
        } finally {
            Container::setInstance($this->app);
        }
    }
}
