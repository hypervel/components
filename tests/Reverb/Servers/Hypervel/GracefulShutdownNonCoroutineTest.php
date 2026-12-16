<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Servers\Hypervel;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Core\Bootstrap\WorkerExitCallback;
use Hypervel\Core\Events\OnWorkerExit;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Reverb\Servers\Hypervel\Contracts\SharedState;
use Hypervel\Reverb\Servers\Hypervel\WebSocketHandler;
use Hypervel\Reverb\Webhooks\DeferredWebhookManager;
use Hypervel\Tests\Reverb\ReverbTestCase;
use JMac\Testing\Double;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Swoole\Coroutine as SwooleCoroutine;
use Swoole\Event;
use Swoole\Server;
use Swoole\WebSocket\Server as WebSocketServer;

class GracefulShutdownNonCoroutineTest extends ReverbTestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testOnWorkerExitDrainsActiveConnectionLifecycleOutsideCoroutine(): void
    {
        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->never();
        $this->app->instance(ExceptionHandler::class, $exceptions);

        $wsServer = Double::for(WebSocketServer::class)->strict();
        $wsServer->expects('disconnect')->with(1, 1001, 'Server restarting')->returns(true);

        $connection = $this->createReverbConnection($this->createSender($wsServer), 1);
        $connection->markConnectionSlotAcquired();
        $this->app->make(SharedState::class)->acquireConnectionSlot($connection->app()->id(), 10);

        $ownerId = Coroutine::create(function () use ($connection): void {
            $lifecycle = $this->addToWebSocketHandler(1, $connection);
            $lifecycle->run(static function (): void {
                EngineCoroutine::yield();
            });
        });

        try {
            $this->triggerWorkerExitOutsideCoroutine();

            $this->assertEmpty(WebSocketHandler::connections());
            $this->assertTrue($connection->hasAcquiredConnectionSlot());
        } finally {
            EngineCoroutine::resumeById($ownerId);
            Event::wait();
        }

        $this->assertFalse($connection->hasAcquiredConnectionSlot());
    }

    #[RunInSeparateProcess]
    public function testOnWorkerExitReportsCoroutineCreationFailureAndRunsLaterListeners(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);

        $exceptions = Double::for(ExceptionHandler::class)->strict();
        $exceptions->expects('report')->with(Argument::type(CoroutineCreateException::class));
        $this->app->instance(ExceptionHandler::class, $exceptions);

        $occupantId = Coroutine::create(static function (): void {
            EngineCoroutine::yield();
        });

        try {
            $this->assertSame(1, SwooleCoroutine::stats()['coroutine_num']);

            $this->triggerWorkerExitOutsideCoroutine();
        } finally {
            EngineCoroutine::resumeById($occupantId);
            Event::wait();
        }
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

    /**
     * Trigger the real worker exit callback outside a coroutine and verify shared shutdown state.
     */
    private function triggerWorkerExitOutsideCoroutine(): void
    {
        $events = $this->app->make('events');
        $laterListenerRan = false;
        $events->listen(OnWorkerExit::class, static function () use (&$laterListenerRan): void {
            $laterListenerRan = true;
        });

        $server = Double::for(Server::class)->strict();
        $server->taskworker = false;

        $coordinator = CoordinatorManager::until(Constants::WORKER_EXIT);

        $this->assertFalse(Coroutine::inCoroutine());

        (new WorkerExitCallback($events))->onWorkerExit($server, 0);

        $this->assertTrue($coordinator->isClosing());
        $this->assertTrue($this->app->make(DeferredWebhookManager::class)->isDraining());
        $this->assertTrue($laterListenerRan);
    }
}
