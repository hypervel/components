<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\CommandSchedulingTest;

use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testbench\TestCase;

class CommandSchedulingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(now()->startOfYear());

        CommandSchedulingTestCommand::$log = [];

        $this->app->instance(Schedule::class, $this->app->make(Kernel::class)->resolveConsoleSchedule());

        Artisan::registerCommand(new CommandSchedulingTestCommand);
    }

    public function testForegroundExecutionOrder(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule
            ->command('test:scheduling')
            ->onOneServer()
            ->before(function () {
                CommandSchedulingTestCommand::$log[] = 'before';
            })
            ->after(function () {
                CommandSchedulingTestCommand::$log[] = 'after';
            });

        // Run schedule three times to simulate multiple servers.
        // onOneServer() should prevent duplicate execution.
        $this->app->instance(Schedule::class, clone $schedule);
        $this->artisan('schedule:run', ['--once' => true])->assertSuccessful();

        $this->app->instance(Schedule::class, clone $schedule);
        $this->artisan('schedule:run', ['--once' => true])->assertSuccessful();

        $this->app->instance(Schedule::class, clone $schedule);
        $this->artisan('schedule:run', ['--once' => true])->assertSuccessful();

        $this->assertEquals(['before', 'handled', 'after'], CommandSchedulingTestCommand::$log);
    }

    public function testForegroundExecutionOrderWithoutOnOneServer(): void
    {
        $schedule = $this->app->make(Schedule::class);

        $schedule
            ->command('test:scheduling')
            ->before(function () {
                CommandSchedulingTestCommand::$log[] = 'before';
            })
            ->after(function () {
                CommandSchedulingTestCommand::$log[] = 'after';
            });

        $this->app->instance(Schedule::class, clone $schedule);
        $this->artisan('schedule:run', ['--once' => true])->assertSuccessful();

        $this->assertEquals(['before', 'handled', 'after'], CommandSchedulingTestCommand::$log);
    }
}

class CommandSchedulingTestCommand extends Command
{
    /** @var string[] */
    public static array $log = [];

    protected ?string $signature = 'test:scheduling';

    protected string $description = 'Test command for scheduling tests.';

    public function handle(): int
    {
        static::$log[] = 'handled';

        return self::SUCCESS;
    }
}
