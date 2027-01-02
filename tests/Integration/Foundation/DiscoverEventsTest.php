<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Events\DiscoverEvents;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\Events\EventOne;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\Events\EventTwo;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\Listeners\Listener;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\ShouldBeDiscoveredListeners\RegisteredListener;
use Hypervel\Tests\Integration\Foundation\Fixtures\EventDiscovery\UnionListeners\UnionListener;
use RuntimeException;

class DiscoverEventsTest extends TestCase
{
    public function testEventsCanBeDiscovered(): void
    {
        $events = $this->app->make(DiscoverEvents::class)->within(__DIR__ . '/Fixtures/EventDiscovery/Listeners');

        $this->assertEquals([
            EventOne::class => [
                Listener::class . '@handle',
                Listener::class . '@handleEventOne',
            ],
            EventTwo::class => [
                Listener::class . '@handleEventTwo',
            ],
        ], $events);
    }

    public function testUnionEventsCanBeDiscovered(): void
    {
        $events = $this->app->make(DiscoverEvents::class)->within(__DIR__ . '/Fixtures/EventDiscovery/UnionListeners');

        $this->assertEquals([
            EventOne::class => [
                UnionListener::class . '@handle',
            ],
            EventTwo::class => [
                UnionListener::class . '@handle',
            ],
        ], $events);
    }

    public function testMultipleDirectoriesCanBeDiscovered(): void
    {
        $events = $this->app->make(DiscoverEvents::class)->within([
            __DIR__ . '/Fixtures/EventDiscovery/Listeners',
            __DIR__ . '/Fixtures/EventDiscovery/UnionListeners',
        ]);

        $this->assertEquals([
            EventOne::class => [
                Listener::class . '@handle',
                Listener::class . '@handleEventOne',
                UnionListener::class . '@handle',
            ],
            EventTwo::class => [
                Listener::class . '@handleEventTwo',
                UnionListener::class . '@handle',
            ],
        ], $events);
    }

    public function testListenersCanOptOutOfDiscovery(): void
    {
        $events = $this->app->make(DiscoverEvents::class)->within(__DIR__ . '/Fixtures/EventDiscovery/ShouldBeDiscoveredListeners');

        $this->assertSame([
            EventOne::class => [
                RegisteredListener::class . '@handle',
            ],
        ], $events);
    }

    public function testMisnamedListenerReportsTheExpectedClassAndFile(): void
    {
        $files = new Filesystem;
        $directory = $this->app->path('MisnamedListeners');
        $path = $directory . '/Example.php';

        try {
            $files->ensureDirectoryExists($directory);
            $files->put($path, '<?php namespace App\MisnamedListeners; class Typo {}');

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIsOrContains('Expected [App\MisnamedListeners\Example] in [' . $path . ']');
            $this->app->make(DiscoverEvents::class)->within($directory);
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testNoExceptionForEmptyDirectories(): void
    {
        $events = $this->app->make(DiscoverEvents::class)->within([]);

        $this->assertSame([], $events);
    }
}
