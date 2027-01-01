<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\Scheduling;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;

class EventPingTest extends TestCase
{
    public function testSchedulerTagsItsOwnHttpClient(): void
    {
        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');
        $client = (fn (Container $container): HttpClient => $this->getHttpClient($container))->call($event, $this->app);

        $this->assertSame([TelescopeTag::SchedulePing], $client->getConfig('telescope_tags'));
    }

    public function testPingRescuesTransferExceptions(): void
    {
        $exceptions = Exceptions::fake();

        $httpMock = new HttpClient([
            'handler' => HandlerStack::create(
                new MockHandler([new Psr7Response(500)])
            ),
        ]);

        $this->instance(HttpClient::class, $httpMock);

        $event = new Event(new EventMutex(CoordinationCache::make()), 'php -i');

        $thenCalled = false;

        $event->pingBefore('https://httpstat.us/500')
            ->then(function () use (&$thenCalled): void {
                $thenCalled = true;
            });

        $event->callBeforeCallbacks($this->app->make(Container::class));
        $event->callAfterCallbacks($this->app->make(Container::class));

        $this->assertTrue($thenCalled);
        $this->assertCount(1, $exceptions->reported());
        $this->assertInstanceOf(ServerException::class, $exceptions->reported()[0]);
    }
}
