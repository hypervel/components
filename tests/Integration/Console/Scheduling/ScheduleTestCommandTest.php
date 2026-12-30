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
use Hypervel\Testing\ConsoleInput;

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
            ->assertOutputContains('No scheduled commands have been defined.');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'missing:command'])
            ->assertExitCode(1)
            ->assertOutputContains('Expected one matching scheduled task, found 0.');
    }

    public function testRunNoMatchingCommand(): void
    {
        $this->schedule->command(BarCommandStub::class);

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'missing:command'])
            ->assertExitCode(1)
            ->assertOutputContains('Expected one matching scheduled task, found 0.');
    }

    public function testRunUsingNameOption(): void
    {
        $this->schedule->command(BarCommandStub::class)->name('bar-command');
        $this->schedule->job(BarJobStub::class);
        $this->schedule->call(fn () => 2)->name('php artisan callback');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'bar:command'])
            ->assertSuccessful()
            ->assertOutputContains('Running [php artisan bar:command]');

        $this->artisan(ScheduleTestCommand::class, ['--name' => BarJobStub::class])
            ->assertSuccessful()
            ->assertOutputContains(sprintf('Running [%s]', BarJobStub::class));

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'php artisan callback'])
            ->assertSuccessful()
            ->assertOutputContains('Running [php artisan callback]')
            ->assertOutputContains('DONE');
    }

    public function testFailedCommandReportsItsExitCode(): void
    {
        $this->schedule->exec('exit 7');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'exit 7'])
            ->assertOutputContains('FAIL')
            ->assertExitCode(7);
    }

    public function testOverlapSkipsTheNamedCallback(): void
    {
        $event = $this->schedule->call(fn () => false)->name('0')->withoutOverlapping();
        $lock = $event->mutex->acquire($event);
        $this->assertNotNull($lock);

        try {
            $this->artisan(ScheduleTestCommand::class, ['--name' => '0'])
                ->assertOutputContains('SKIPPED')
                ->assertSuccessful();
        } finally {
            $lock->release();
        }

        $this->artisan(ScheduleTestCommand::class, ['--name' => '0'])
            ->assertOutputContains('FAIL')
            ->assertExitCode(1);

        $this->assertFalse($event->mutex->exists($event));
    }

    public function testClearCacheSkipsUnprotectedTasksOnAStoreWithoutLocks(): void
    {
        config(['cache.stores.storage' => ['driver' => 'storage']]);
        $this->schedule->useCache('storage');
        $this->schedule->command(BarCommandStub::class);
        $this->schedule->call(fn () => true);

        $this->artisan('schedule:clear-cache')
            ->assertOutputContains('No overlap locks were found.')
            ->assertSuccessful();
    }

    public function testClearCacheNamesTheCallbackAndForcesRelease(): void
    {
        $event = $this->schedule->call(fn () => true)->name('weekly')->withoutOverlapping();
        $this->assertNotNull($event->mutex->acquire($event));

        $this->artisan('schedule:clear-cache')
            ->assertOutputContains('Clearing lock for [weekly]')
            ->assertSuccessful();

        $this->assertFalse($event->mutex->exists($event));
    }

    public function testDuplicateChoicesPreserveBracketsInTheName(): void
    {
        $this->schedule->call(fn () => true)->name('import [1]');
        $this->schedule->call(fn () => false)->name('import [1]');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'import [1]'])
            ->assertExitCode(1)
            ->assertOutputContains('Expected one matching scheduled task, found 2.');

        $input = (new ConsoleInput)
            ->choice('Which command would you like to run?', 'import [1] [0]', ['import [1] [0]', 'import [1] [1]'], true);

        $this->artisan(ScheduleTestCommand::class, input: $input)
            ->assertOutputContains('DONE')
            ->assertSuccessful();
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
            ->assertOutputContains('Running [php artisan bar:command] normally in background');

        $this->assertTrue($event->runInBackground);
        $this->assertTrue($callbackRan);
    }

    public function testRunUsingChoices(): void
    {
        $this->schedule->command(BarCommandStub::class)->name('bar-command');
        $this->schedule->job(BarJobStub::class);
        $this->schedule->call(fn () => false)->name('0');
        $this->schedule->call(fn () => true)->name('00');

        $input = (new ConsoleInput)
            ->choice(
                'Which command would you like to run?',
                '00',
                ['php artisan bar:command', BarJobStub::class, '0', '00'],
                true
            );

        $this->artisan(ScheduleTestCommand::class, input: $input)
            ->assertSuccessful()
            ->assertOutputContains('Running [00]');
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
