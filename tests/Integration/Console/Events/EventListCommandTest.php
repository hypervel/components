<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Events;

use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\EventListCommand;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testing\ParallelTesting;

use function dirname;
use function json_decode;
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
            ->expectsOutputToContain("Your application doesn't have any events matching the given criteria.");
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
            ->expectsOutputToContain('ExampleSubscriberEventName')
            ->expectsOutputToContain('⇂ Hypervel\Tests\Integration\Console\Events\ExampleSubscriber@a')
            ->expectsOutputToContain('Hypervel\Tests\Integration\Console\Events\ExampleBroadcastEvent (ShouldBroadcast)')
            ->expectsOutputToContain('⇂ Hypervel\Tests\Integration\Console\Events\ExampleBroadcastListener')
            ->expectsOutputToContain('Hypervel\Tests\Integration\Console\Events\ExampleEvent')
            ->expectsOutputToContain('⇂ Closure at: ' . __FILE__ . ':' . $closureLineNumber);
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

            $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class, ['--json' => true]);

            $expected = 'Closure at: nested' . $base . '/listener.php:1';
            $this->assertSame(
                $expected,
                json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)[0]['listeners'][0],
            );

            $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class);
            $this->assertStringContainsString($expected, Artisan::output());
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
            ->doesntExpectOutput('  ExampleSubscriberEventName')
            ->expectsOutputToContain('ExampleEvent');
    }

    public function testDisplayFilteredByListener(): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);

        $this->artisan(EventListCommand::class, ['--listener' => 'ExampleQueueListener'])
            ->assertSuccessful()
            ->expectsOutputToContain('ExampleEvent')
            ->expectsOutputToContain('ExampleQueueListener');
    }

    public function testDisplayFilteredByListenerExcludesNonMatching(): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);

        $this->artisan(EventListCommand::class, ['--listener' => 'BroadcastListener'])
            ->assertSuccessful()
            ->expectsOutputToContain('ExampleBroadcastEvent')
            ->expectsOutputToContain('ExampleBroadcastListener');
    }

    public function testDisplayFilteredByListenerAsJson(): void
    {
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);

        $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class, [
            '--listener' => 'ExampleListener',
            '--json' => true,
        ]);
        $output = Artisan::output();

        $this->assertJson($output);
        $this->assertStringContainsString('ExampleListener', $output);
        $this->assertStringNotContainsString('ExampleQueueListener', $output);
        $this->assertStringNotContainsString('ExampleBroadcastListener', $output);
    }

    public function testDisplayEmptyListAsJson(): void
    {
        $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class, ['--json' => true]);
        $output = Artisan::output();

        $this->assertJson($output);
        $this->assertJsonStringEqualsJsonString('[]', $output);
    }

    public function testDisplayEventsAsJson(): void
    {
        $this->dispatcher->subscribe(ExampleSubscriber::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleQueueListener::class);
        $this->dispatcher->listen(ExampleBroadcastEvent::class, ExampleBroadcastListener::class);
        $this->dispatcher->listen(ExampleEvent::class, fn () => '');
        $closureLineNumber = __LINE__ - 1;

        $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class, ['--json' => true]);
        $output = Artisan::output();

        $this->assertJson($output);
        $this->assertStringContainsString('ExampleSubscriberEventName', $output);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleSubscriber@a'), $output);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleBroadcastEvent (ShouldBroadcast)'), $output);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleBroadcastListener'), $output);
        $this->assertStringContainsString(json_encode('Hypervel\Tests\Integration\Console\Events\ExampleEvent'), $output);
        $this->assertStringContainsString(json_encode('Closure at: ' . __FILE__ . ':' . $closureLineNumber), $output);
    }

    public function testDisplayFilteredEventAsJson(): void
    {
        $this->dispatcher->subscribe(ExampleSubscriber::class);
        $this->dispatcher->listen(ExampleEvent::class, ExampleListener::class);

        $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class, [
            '--event' => 'ExampleEvent',
            '--json' => true,
        ]);
        $output = Artisan::output();

        $this->assertJson($output);
        $this->assertStringContainsString('ExampleEvent', $output);
        $this->assertStringContainsString('ExampleListener', $output);
        $this->assertStringNotContainsString('ExampleSubscriberEventName', $output);
    }

    public function testDisplayNumericEventNames(): void
    {
        $this->dispatcher->listen('123', ExampleListener::class);

        $this->artisan(EventListCommand::class, ['--event' => '123'])
            ->assertSuccessful()
            ->expectsOutputToContain('123')
            ->expectsOutputToContain('ExampleListener');

        $this->withoutMockingConsoleOutput()->artisan(EventListCommand::class, [
            '--event' => '123',
            '--json' => true,
        ]);

        $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('123', $decoded[0]['event']);
        $this->assertSame([ExampleListener::class], $decoded[0]['listeners']);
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
