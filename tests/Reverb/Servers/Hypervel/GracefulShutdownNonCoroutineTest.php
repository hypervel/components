<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Servers\Hypervel;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Core\Events\OnWorkerExit;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Reverb\Servers\Hypervel\WebSocketHandler;
use Hypervel\Reverb\Webhooks\DeferredWebhookManager;
use Hypervel\Tests\Reverb\ReverbTestCase;
use JMac\Testing\Double;
use Swoole\Server;
use Swoole\WebSocket\Server as WebSocketServer;

class GracefulShutdownNonCoroutineTest extends ReverbTestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testOnWorkerExitDrainsActiveConnectionLifecycleOutsideCoroutine(): void
    {
        $this->assertFalse(Coroutine::inCoroutine());

        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->never();
        $this->app->instance(ExceptionHandler::class, $exceptions);

        $wsServer = Double::for(WebSocketServer::class)->strict();
        $wsServer->expects('disconnect')->with(1, 1001, 'Server restarting')->returns(true);

        $connection = $this->createReverbConnection($this->createSender($wsServer), 1);
        $connection->markConnectionSlotAcquired();
        $this->app->make(SharedState::class)->acquireConnectionSlot($connection->app()->id(), 10);

        $this->runInCoroutine(function () use ($connection): void {
            $this->addToWebSocketHandler(1, $connection);
        });

        $this->assertFalse(Coroutine::inCoroutine());

        $events = $this->app->make('events');
        $laterListenerRan = false;
        $events->listen(OnWorkerExit::class, static function () use (&$laterListenerRan): void {
            $laterListenerRan = true;
        });

        $server = Double::for(Server::class)->strict();
        $server->taskworker = false;

        $events->dispatch(new OnWorkerExit($server, 0));

        $this->assertTrue($this->app->make(DeferredWebhookManager::class)->isDraining());
        $this->assertTrue($laterListenerRan);
        $this->assertEmpty(WebSocketHandler::connections());
        $this->assertFalse($connection->hasAcquiredConnectionSlot());
    }

    public function testTaskWorkerExitDoesNotDrainOutsideCoroutine(): void
    {
        $this->assertFalse(Coroutine::inCoroutine());

        $wsServer = Double::for(WebSocketServer::class)->strict();
        $wsServer->expects('disconnect')->never();

        $connection = $this->createReverbConnection($this->createSender($wsServer), 1);

        $this->runInCoroutine(function () use ($connection): void {
            $this->addToWebSocketHandler(1, $connection);
        });

        $server = Double::for(Server::class)->strict();
        $server->taskworker = true;

        try {
            $this->app->make('events')->dispatch(new OnWorkerExit($server, 1));

            $this->assertFalse($this->app->make(DeferredWebhookManager::class)->isDraining());
            $this->assertArrayHasKey(1, WebSocketHandler::connections());
        } finally {
            $this->runInCoroutine(static function (): void {
                WebSocketHandler::takeConnection(1);
            });
        }
    }
}
