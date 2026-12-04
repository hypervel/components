<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Testing;

use Hypervel\Ssh\Console\BenchmarkCommand;
use Hypervel\Ssh\Console\SoakCommand;
use Hypervel\Testing\PHPUnit\AfterEachTestSubscriber;
use Hypervel\Tests\TestCase;
use ReflectionClass;

class TestStateTest extends TestCase
{
    /**
     * Assert each command owns an independent prohibition flag.
     */
    public function testCommandProhibitionStateIsIndependent(): void
    {
        BenchmarkCommand::prohibit();

        $this->assertTrue($this->prohibited(BenchmarkCommand::class));
        $this->assertFalse($this->prohibited(SoakCommand::class));

        SoakCommand::prohibit();
        BenchmarkCommand::prohibit(false);

        $this->assertFalse($this->prohibited(BenchmarkCommand::class));
        $this->assertTrue($this->prohibited(SoakCommand::class));
    }

    /**
     * Assert the framework cleanup flushes both prohibition flags.
     */
    public function testFrameworkCleanupFlushesCommandProhibitionState(): void
    {
        BenchmarkCommand::prohibit();
        SoakCommand::prohibit();

        (new AfterEachTestSubscriber)->flushStateAfterTest();

        $this->assertFalse($this->prohibited(BenchmarkCommand::class));
        $this->assertFalse($this->prohibited(SoakCommand::class));
    }

    /**
     * Determine whether a command is prohibited.
     *
     * @param class-string $command
     */
    protected function prohibited(string $command): bool
    {
        return (bool) (new ReflectionClass($command))
            ->getStaticPropertyValue('prohibitedFromRunning');
    }
}
