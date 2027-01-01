<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Events;

use Hypervel\Console\Application;
use Hypervel\Console\Command;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\AfterHandle;
use Hypervel\Console\Events\ArtisanStarting;
use Hypervel\Console\Events\BeforeHandle;
use Hypervel\Console\Events\CommandFinished;
use Hypervel\Console\Events\CommandStarting;
use Hypervel\Console\Events\ScheduledBackgroundTaskFinished;
use Hypervel\Console\Events\ScheduledTaskFailed;
use Hypervel\Console\Events\ScheduledTaskFinished;
use Hypervel\Console\Events\ScheduledTaskSkipped;
use Hypervel\Console\Events\ScheduledTaskStarting;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class EventsTest extends TestCase
{
    use VerifiesDoubles;

    public function testArtisanStartingCarriesApplication(): void
    {
        $app = Double::for(Application::class)->strict();

        $event = new ArtisanStarting($app);

        $this->assertSame($app, $event->artisan);
    }

    public function testCommandStartingCarriesData(): void
    {
        $input = new ArrayInput([]);
        $output = new NullOutput;

        $event = new CommandStarting('migrate', $input, $output);

        $this->assertSame('migrate', $event->command);
        $this->assertSame($input, $event->input);
        $this->assertSame($output, $event->output);
    }

    public function testCommandFinishedCarriesData(): void
    {
        $input = new ArrayInput([]);
        $output = new NullOutput;

        $event = new CommandFinished('migrate', $input, $output, 0);

        $this->assertSame('migrate', $event->command);
        $this->assertSame($input, $event->input);
        $this->assertSame($output, $event->output);
        $this->assertSame(0, $event->exitCode);
    }

    public function testCommandFinishedCarriesNonZeroExitCode(): void
    {
        $event = new CommandFinished('migrate', new ArrayInput([]), new NullOutput, 1);

        $this->assertSame(1, $event->exitCode);
    }

    public function testBeforeHandleCarriesCommandAndInput(): void
    {
        $command = Double::for(Command::class)->strict();
        $input = new ArrayInput([]);

        $event = new BeforeHandle($command, $input);

        $this->assertSame($command, $event->command);
        $this->assertSame($input, $event->input);
    }

    public function testAfterHandleCarriesCommand(): void
    {
        $command = Double::for(Command::class)->strict();

        $event = new AfterHandle($command);

        $this->assertSame($command, $event->command);
    }

    public function testAfterExecuteCarriesExecutionData(): void
    {
        $command = Double::for(Command::class)->strict();
        $throwable = new RuntimeException('Execute failed');
        $input = new ArrayInput([]);
        $event = new AfterExecute($command, $throwable, $input, 1);

        $this->assertSame($command, $event->command);
        $this->assertSame($throwable, $event->throwable);
        $this->assertSame($input, $event->input);
        $this->assertSame(1, $event->exitCode);
    }

    public function testScheduledTaskStartingCarriesTask(): void
    {
        $task = new Event(new EventMutex(CoordinationCache::make()), 'php foo');

        $event = new ScheduledTaskStarting($task);

        $this->assertSame($task, $event->task);
    }

    public function testScheduledTaskFinishedCarriesTaskAndRuntime(): void
    {
        $task = new Event(new EventMutex(CoordinationCache::make()), 'php foo');

        $event = new ScheduledTaskFinished($task, 1.23);

        $this->assertSame($task, $event->task);
        $this->assertSame(1.23, $event->runtime);
    }

    public function testScheduledTaskSkippedCarriesTask(): void
    {
        $task = new Event(new EventMutex(CoordinationCache::make()), 'php foo');

        $event = new ScheduledTaskSkipped($task);

        $this->assertSame($task, $event->task);
    }

    public function testScheduledTaskFailedCarriesTaskAndException(): void
    {
        $task = new Event(new EventMutex(CoordinationCache::make()), 'php foo');
        $exception = new RuntimeException('Task failed');

        $event = new ScheduledTaskFailed($task, $exception);

        $this->assertSame($task, $event->task);
        $this->assertSame($exception, $event->exception);
    }

    public function testScheduledBackgroundTaskFinishedCarriesTask(): void
    {
        $task = new Event(new EventMutex(CoordinationCache::make()), 'php foo');

        $event = new ScheduledBackgroundTaskFinished($task);

        $this->assertSame($task, $event->task);
    }
}
