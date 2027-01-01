<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Scheduling;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Queue\Events\QueuePaused;
use Hypervel\Queue\Events\QueuesPaused;
use Hypervel\Queue\Events\QueuesResumed;
use Hypervel\Queue\Worker;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class QueuePauseCommandTest extends TestCase
{
    /**
     * Configure the test environment.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('cache.default', 'array');
    }

    public function testDispatchesEvent(): void
    {
        Event::fake();

        $this->artisan('queue:pause default')->assertSuccessful();

        Event::assertDispatched(QueuePaused::class);
    }

    public function testPausesAndResumesTheGivenConnectionAndQueue(): void
    {
        Event::fake();

        $this->artisan('queue:pause redis:emails')->assertSuccessful();

        Event::assertDispatched(QueuePaused::class, fn (QueuePaused $event): bool => $event->connectionName === 'redis' && $event->queue === 'emails');
        $this->assertTrue(Queue::isPaused('emails', 'redis'));

        $this->artisan('queue:resume redis:emails')->assertSuccessful();

        $this->assertFalse(Queue::isPaused('emails', 'redis'));
    }

    public function testOnlyTheFirstColonSeparatesTheConnection(): void
    {
        $this->artisan('queue:pause', ['queue' => 'redis:mail:high'])->assertSuccessful();

        $this->assertTrue(Queue::isPaused('mail:high', 'redis'));

        $this->artisan('queue:resume', ['queue' => 'redis:mail:high'])->assertSuccessful();

        $this->assertFalse(Queue::isPaused('mail:high', 'redis'));
    }

    #[TestWith(['queue:pause', 'redis:'])]
    #[TestWith(['queue:pause', ':default'])]
    #[TestWith(['queue:resume', ':emails'])]
    #[TestWith(['queue:resume', 'redis: '])]
    public function testABlankConnectionOrQueueFailsWithoutChangingPauseState(string $command, string $target): void
    {
        $connection = Queue::getDefaultDriver();
        Queue::pause('emails', $connection);
        Queue::pause('emails', 'redis');

        $this->artisan($command, ['queue' => $target])
            ->assertOutputContains("The queue [{$target}] must be a queue name or [connection:queue], with neither part blank.")
            ->assertFailed();

        foreach ([$connection, 'redis'] as $name) {
            $this->assertTrue(Queue::isPaused('emails', $name));
            $this->assertFalse(Queue::isPaused('default', $name));
        }
    }

    public function testPauseAllDispatchesEvent(): void
    {
        Event::fake();

        $this->artisan('queue:pause --all')->assertSuccessful();

        Event::assertDispatched(QueuesPaused::class);
    }

    public function testResumeAllDispatchesEvent(): void
    {
        Event::fake();

        $this->artisan('queue:resume --all')->assertSuccessful();

        Event::assertDispatched(QueuesResumed::class);
    }

    public function testDisabledError(): void
    {
        Event::fake();

        Worker::$pausable = false;

        $this->artisan('queue:pause default')->assertFailed();

        Event::assertNotDispatched(QueuePaused::class);
    }

    public function testContinueAliasResumesAllQueues(): void
    {
        Queue::pauseAll();
        $this->assertTrue(Queue::isPaused('default', 'redis'));

        $this->artisan('queue:continue --all')->assertSuccessful();

        $this->assertFalse(Queue::isPaused('default', 'redis'));
    }

    #[DataProvider('commandsWithoutQueue')]
    public function testQueueNameIsRequiredWithoutAll(string $command, array $arguments): void
    {
        Event::fake();
        $connection = Queue::getDefaultDriver();
        Queue::pause('emails', $connection);

        $this->artisan($command, $arguments)
            ->assertOutputContains('A queue name is required unless the --all option is used.')
            ->assertFailed();

        $this->assertTrue(Queue::isPaused('emails', $connection));
        $this->assertFalse(Queue::isPaused('default', $connection));
        Event::assertNotDispatched(QueuesPaused::class);
        Event::assertNotDispatched(QueuesResumed::class);
    }

    /**
     * Provide missing and empty queue arguments for both commands.
     */
    public static function commandsWithoutQueue(): array
    {
        return [
            ['queue:pause', []],
            ['queue:pause', ['queue' => '']],
            ['queue:resume', []],
            ['queue:resume', ['queue' => '']],
        ];
    }

    public function testDisabledErrorPreventsGlobalPause(): void
    {
        Event::fake();
        Worker::$pausable = false;

        $this->artisan('queue:pause --all')
            ->assertOutputContains('Queue pausing is currently disabled.')
            ->assertFailed();

        $this->assertFalse(Queue::isPaused('default', 'redis'));
        Event::assertNotDispatched(QueuesPaused::class);
    }

    public function testZeroQueueNameCanBePausedAndResumed(): void
    {
        $connection = Queue::getDefaultDriver();

        $this->artisan('queue:pause', ['queue' => '0'])->assertSuccessful();

        $this->assertTrue(Queue::isPaused('0', $connection));
        $this->assertFalse(Queue::isPaused('default', $connection));

        $this->artisan('queue:resume', ['queue' => '0'])->assertSuccessful();

        $this->assertFalse(Queue::isPaused('0', $connection));
    }
}
