<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Scheduling\ScheduleTestCommandTest;

use Hypervel\Console\Command;
use Hypervel\Console\Commands\ScheduleTestCommand;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testbench\TestCase;

use function sprintf;

class ScheduleTestCommandTest extends TestCase
{
    public Schedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(now()->startOfYear());

        $this->schedule = $this->app->instance(Schedule::class, $this->app->make(Kernel::class)->resolveConsoleSchedule());

        Artisan::registerCommand(new BarCommandStub);
    }

    public function testRunNoDefinedCommands(): void
    {
        $this->artisan(ScheduleTestCommand::class)
            ->assertSuccessful()
            ->expectsOutputToContain('No scheduled commands have been defined.');
    }

    public function testRunNoMatchingCommand(): void
    {
        $this->schedule->command(BarCommandStub::class);

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'missing:command'])
            ->assertSuccessful()
            ->expectsOutputToContain('No matching scheduled command found.');
    }

    public function testRunUsingNameOption(): void
    {
        $this->schedule->command(BarCommandStub::class)->name('bar-command');
        $this->schedule->job(BarJobStub::class);
        $this->schedule->call(fn () => true)->name('callback');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'bar:command'])
            ->assertSuccessful()
            ->expectsOutputToContain('Running [php artisan bar:command]');

        $this->artisan(ScheduleTestCommand::class, ['--name' => BarJobStub::class])
            ->assertSuccessful()
            ->expectsOutputToContain(sprintf('Running [%s]', BarJobStub::class));

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'callback'])
            ->assertSuccessful()
            ->expectsOutputToContain('Running [callback]');
    }

    public function testRunDoesNotMutateBackgroundExecutionOnTheScheduledEvent(): void
    {
        $callbackRan = false;

        $event = $this->schedule->command(BarCommandStub::class)
            ->runInBackground()
            ->onSuccess(function () use (&$callbackRan): void {
                $callbackRan = true;
            });

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'bar:command'])
            ->assertSuccessful()
            ->expectsOutputToContain('Running [php artisan bar:command] normally in background');

        $this->assertTrue($event->runInBackground);
        $this->assertTrue($callbackRan);
    }

    public function testRunUsingChoices(): void
    {
        $this->schedule->command(BarCommandStub::class)->name('bar-command');
        $this->schedule->job(BarJobStub::class);
        $this->schedule->call(fn () => true)->name('callback');

        $this->artisan(ScheduleTestCommand::class)
            ->assertSuccessful()
            ->expectsChoice(
                'Which command would you like to run?',
                'callback',
                ['php artisan bar:command', BarJobStub::class, 'callback'],
                true
            )
            ->expectsOutputToContain('Running [callback]');
    }
}

class BarCommandStub extends Command
{
    protected ?string $signature = 'bar:command';

    protected string $description = 'This is the description of the command.';

    public function handle(): void
    {
    }
}

class BarJobStub
{
    public function __invoke(): void
    {
    }
}
