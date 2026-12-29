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

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'missing:command'])
            ->assertExitCode(1)
            ->expectsOutputToContain('Expected one matching scheduled task, found 0.');
    }

    public function testRunNoMatchingCommand(): void
    {
        $this->schedule->command(BarCommandStub::class);

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'missing:command'])
            ->assertExitCode(1)
            ->expectsOutputToContain('Expected one matching scheduled task, found 0.');
    }

    public function testRunUsingNameOption(): void
    {
        $this->schedule->command(BarCommandStub::class)->name('bar-command');
        $this->schedule->job(BarJobStub::class);
        $this->schedule->call(fn () => 2)->name('php artisan callback');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'bar:command'])
            ->assertSuccessful()
            ->expectsOutputToContain('Running [php artisan bar:command]');

        $this->artisan(ScheduleTestCommand::class, ['--name' => BarJobStub::class])
            ->assertSuccessful()
            ->expectsOutputToContain(sprintf('Running [%s]', BarJobStub::class));

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'php artisan callback'])
            ->assertSuccessful()
            ->expectsOutputToContain('Running [php artisan callback]')
            ->expectsOutputToContain('DONE');
    }

    public function testFailedCommandReportsItsExitCode(): void
    {
        $this->schedule->exec('exit 7');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'exit 7'])
            ->expectsOutputToContain('FAIL')
            ->assertExitCode(7);
    }

    public function testOverlapSkipsTheNamedCallback(): void
    {
        $event = $this->schedule->call(fn () => false)->name('0')->withoutOverlapping();
        $lock = $event->mutex->acquire($event);
        $this->assertNotNull($lock);

        try {
            $this->artisan(ScheduleTestCommand::class, ['--name' => '0'])
                ->expectsOutputToContain('SKIPPED')
                ->assertSuccessful()
                ->run();
        } finally {
            $lock->release();
        }

        $this->artisan(ScheduleTestCommand::class, ['--name' => '0'])
            ->expectsOutputToContain('FAIL')
            ->assertExitCode(1)
            ->run();

        $this->assertFalse($event->mutex->exists($event));
    }

    public function testClearCacheSkipsUnprotectedTasksOnAStoreWithoutLocks(): void
    {
        config(['cache.stores.storage' => ['driver' => 'storage']]);
        $this->schedule->useCache('storage');
        $this->schedule->command(BarCommandStub::class);
        $this->schedule->call(fn () => true);

        $this->artisan('schedule:clear-cache')
            ->expectsOutputToContain('No overlap locks were found.')
            ->assertSuccessful()
            ->run();
    }

    public function testClearCacheNamesTheCallbackAndForcesRelease(): void
    {
        $event = $this->schedule->call(fn () => true)->name('weekly')->withoutOverlapping();
        $this->assertNotNull($event->mutex->acquire($event));

        $this->artisan('schedule:clear-cache')
            ->expectsOutputToContain('Clearing lock for [weekly]')
            ->assertSuccessful()
            ->run();

        $this->assertFalse($event->mutex->exists($event));
    }

    public function testDuplicateChoicesPreserveBracketsInTheName(): void
    {
        $this->schedule->call(fn () => true)->name('import [1]');
        $this->schedule->call(fn () => false)->name('import [1]');

        $this->artisan(ScheduleTestCommand::class, ['--name' => 'import [1]'])
            ->assertExitCode(1)
            ->expectsOutputToContain('Expected one matching scheduled task, found 2.');

        $this->artisan(ScheduleTestCommand::class)
            ->expectsChoice('Which command would you like to run?', 'import [1] [0]', ['import [1] [0]', 'import [1] [1]'], true)
            ->expectsOutputToContain('DONE')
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
            ->expectsOutputToContain('Running [php artisan bar:command] normally in background');

        $this->assertTrue($event->runInBackground);
        $this->assertTrue($callbackRan);
    }

    public function testRunUsingChoices(): void
    {
        $this->schedule->command(BarCommandStub::class)->name('bar-command');
        $this->schedule->job(BarJobStub::class);
        $this->schedule->call(fn () => false)->name('0');
        $this->schedule->call(fn () => true)->name('00');

        $this->artisan(ScheduleTestCommand::class)
            ->assertSuccessful()
            ->expectsChoice(
                'Which command would you like to run?',
                '00',
                ['php artisan bar:command', BarJobStub::class, '0', '00'],
                true
            )
            ->expectsOutputToContain('Running [00]');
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
