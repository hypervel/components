<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Events;

use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\EventListCommand;
use Hypervel\Testing\ParallelTesting;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function dirname;
use function json_encode;

class EventListCommandTest extends \Hypervel\Testbench\TestCase
{
    public $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatcher = new Dispatcher;
        EventListCommand::resolveEventsUsing(fn () => $this->dispatcher);
    }

    public function testDisplayEmptyList(): void
    {
        $this->artisan(EventListCommand::class)
            ->assertSuccessful()
            ->assertOutputContains("Your application doesn't have any events matching the given criteria.");
    }

    public function testDisplayEvents(): void
    {
        $this->dispatcher->subscribe(ExampleSubscriber::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);
        $this->dispatcher->listen(ExampleEvent::class, fn () => '');
        $closureLineNumber = __LINE__ - 1;

        $this->artisan(EventListCommand::class)
            ->assertSuccessful()
            ->assertOutputContains('ExampleSubscriberEventName')
            ->assertOutputContains('⇂ Hypervel\Tests\Integration\Console\Events\ExampleSubscriber@a')
            ->assertOutputContains('Hypervel\Tests\Integration\Console\Events\ExampleBroadcastEvent (ShouldBroadcast)')
            ->assertOutputContains('⇂ Hypervel\Tests\Integration\Console\Events\ExampleBroadcastListener')
            ->assertOutputContains('Hypervel\Tests\Integration\Console\Events\ExampleEvent')
            ->assertOutputContains('⇂ Closure at: ' . __FILE__ . ':' . $closureLineNumber);
    }

    public function testClosurePathRemovesOnlyTheLeadingApplicationDirectory(): void
    {
        $root = ParallelTesting::tempDir('EventListPaths');
        $base = $root . '/app';
        $path = $base . '/nested' . $base . '/listener.php';
        $files = new Filesystem;
        $files->deleteDirectory($root);
        $originalBasePath = $this->app->basePath();

        try {
            $files->ensureDirectoryExists(dirname($path));
            $files->put($path, '<?php return static fn () => null;');
            $this->dispatcher->listen('example.event', require $path);
            $this->app->setBasePath($base);

            $result = $this->artisan(EventListCommand::class, ['--json' => true])->assertSuccessful();

            $expected = 'Closure at: nested' . $base . '/listener.php:1';
            $this->assertSame(
                $expected,
                $result->json()[0]['listeners'][0]['listener'],
            );

            $result = $this->artisan(EventListCommand::class)->assertSuccessful();
            $this->assertStringContainsString($expected, $result->output());
        } finally {
            $this->app->setBasePath($originalBasePath);
            $files->deleteDirectory($root);
        }
    }

    public function testDisplayFilteredEvent(): void
    {
        $this->dispatcher->subscribe(ExampleSubscriber::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);

        $this->artisan(EventListCommand::class, ['--event' => 'ExampleEvent'])
            ->assertSuccessful()
            ->assertOutputMissing('ExampleSubscriberEventName')
            ->assertOutputContains('ExampleEvent');
    }

    public function testDisplayFilteredByListener(): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);

        $this->artisan(EventListCommand::class, ['--listener' => 'ExampleQueueListener'])
            ->assertSuccessful()
            ->assertOutputContains('ExampleEvent')
            ->assertOutputContains('ExampleQueueListener');
    }

    public function testDisplayFilteredByListenerExcludesNonMatching(): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);

        $this->artisan(EventListCommand::class, ['--listener' => 'BroadcastListener'])
            ->assertSuccessful()
            ->assertOutputContains('ExampleBroadcastEvent')
            ->assertOutputContains('ExampleBroadcastListener');
    }

    public function testDisplayFilteredByListenerAsJson(): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);

        $output = $this->artisan(EventListCommand::class, [
            '--listener' => 'ExampleListener',
            '--json' => true,
        ])->assertSuccessful()->output();

        $this->assertJson($output);
        $this->assertStringContainsString('ExampleListener', $output);
        $this->assertStringNotContainsString('ExampleQueueListener', $output);
        $this->assertStringNotContainsString('ExampleBroadcastListener', $output);
    }

    public function testDisplayEmptyListAsJson(): void
    {
        $output = $this->artisan(EventListCommand::class, ['--json' => true])->assertSuccessful()->output();

        $this->assertJson($output);
        $this->assertJsonStringEqualsJsonString('[]', $output);
    }

    public function testDisplayEventsAsJson(): void
    {
        $this->dispatcher->subscribe(ExampleSubscriber::class);
        $listener = new class extends ExampleListener implements ShouldQueue {
            /**
             * Handle the event when registered as an instance.
             */
            public function __invoke(): void
            {
            }
        };
        $this->dispatcher->listen(ExampleEvent::class, $listener);
        $this->dispatcher->listen(ExampleEvent::class, [$listener, 'handle']);
        $this->dispatcher->listen(ExampleEvent::class, [$listener::class, 'handle']);
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);
        $this->dispatcher->listen(ExampleEvent::class, fn () => '');
        $closureLineNumber = __LINE__ - 1;

        $result = $this->artisan(EventListCommand::class, ['--json' => true])->assertSuccessful();
        $output = $result->output();
        $events = array_column($result->json(), null, 'event');

        $this->assertJson($output);
        $this->assertStringContainsString('ExampleSubscriberEventName', $output);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleSubscriber@a'), $output);
        $this->assertStringContainsString('@__invoke"', $output);
        $this->assertStringContainsString('@handle"', $output);
        $this->assertStringNotContainsString('(Should', $output);
        // The dispatcher can queue only the two listeners registered by class name.
        $this->assertSame(
            [false, false, true, false, true, false],
            array_column($events[ExampleEvent::class]['listeners'], 'should_queue'),
        );
        $this->assertFalse($events[ExampleEvent::class]['should_broadcast']);
        $this->assertTrue($events[ExampleBroadcastEvent::class]['should_broadcast']);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleBroadcastListener'), $output);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleEvent'), $output);
        $this->assertStringContainsString(json_encode('Closure at: ' . __FILE__ . ':' . $closureLineNumber), $output);
    }

    public function testDisplayFilteredEventAsJson(): void
    {
        $this->dispatcher->subscribe(ExampleSubscriber::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);

        $output = $this->artisan(EventListCommand::class, [
            '--event' => 'ExampleEvent',
            '--json' => true,
        ])->assertSuccessful()->output();

        $this->assertJson($output);
        $this->assertStringContainsString('ExampleEvent', $output);
        $this->assertStringContainsString('ExampleListener', $output);
        $this->assertStringNotContainsString('ExampleSubscriberEventName', $output);
    }

    #[TestWith(['--event'])]
    #[TestWith(['--listener'])]
    public function testABlankFilterFailsInsteadOfListingEveryEvent(string $option): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);

        $this->artisan(EventListCommand::class, [$option => '', '--json' => true])
            ->assertFailed()
            ->assertOutputContains("The {$option} option requires a value.");
    }

    protected function tearDown(): void
    {
        EventListCommand::resolveEventsUsing(null);

        parent::tearDown();
    }
}

class ExampleSubscriber
{
    public function subscribe()
    {
        return [
            'ExampleSubscriberEventName' => [
                self::class . '@a',
                self::class . '@b',
            ],
        ];
    }

    public function a()
    {
    }

    public function b()
    {
    }
}

class ExampleEvent
{
}

class ExampleBroadcastEvent implements ShouldBroadcast
{
    public function broadcastOn(): \Hypervel\Broadcasting\Channel|array
    {
        return [];
    }
}

class ExampleListener
{
    public function handle()
    {
    }
}

class ExampleQueueListener implements ShouldQueue
{
    public function handle()
    {
    }
}

class ExampleBroadcastListener
{
    public function handle()
    {
    }
}
