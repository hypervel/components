<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tinker;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Testbench\TestCase;
use Hypervel\Tinker\TinkerServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

use function Hypervel\Coroutine\run;
use function pcntl_signal;
use function pcntl_signal_get_handler;

class TinkerCommandSignalTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    protected function getPackageProviders(Application $app): array
    {
        return [TinkerServiceProvider::class];
    }

    #[DataProvider('directExecutionOutcomeProvider')]
    public function testDirectExecutionPreservesTheSigintHandler(string $code, int $exitCode): void
    {
        $originalHandler = pcntl_signal_get_handler(SIGINT);
        $sentinelHandler = static function (): void {
        };

        pcntl_signal(SIGINT, $sentinelHandler);

        try {
            $actualExitCode = null;
            run(function () use ($code, &$actualExitCode): void {
                $actualExitCode = $this->artisan('tinker', ['--execute' => $code])->exitCode();
            });

            $this->assertSame($exitCode, $actualExitCode);

            $this->assertSame($sentinelHandler, pcntl_signal_get_handler(SIGINT));
        } finally {
            pcntl_signal(SIGINT, $originalHandler);
        }
    }

    public static function directExecutionOutcomeProvider(): array
    {
        return [
            ['echo "hello";', 0],
            ['throw new \Exception("fail");', 1],
        ];
    }
}
