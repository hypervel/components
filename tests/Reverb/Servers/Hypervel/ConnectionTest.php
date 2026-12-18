<?php

declare(strict_types=1);

namespace Hypervel\Tests\Reverb\Servers\Hypervel;

use Hypervel\Reverb\Servers\Hypervel\Connection;
use Hypervel\Tests\Reverb\ReverbTestCase;
use Hypervel\WebSocketServer\Exceptions\WebSocketMessageException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use Swoole\WebSocket\Server as WebSocketServer;

class ConnectionTest extends ReverbTestCase
{
    public function testIdReturnsFd(): void
    {
        $connection = new Connection($this->server(), 42);

        $this->assertSame(42, $connection->id());
    }

    public function testSendPushesATextFrame(): void
    {
        $server = $this->server();
        $server->expects('push')->with(42, 'hello', WEBSOCKET_OPCODE_TEXT)->returns(true);

        $connection = new Connection($server, 42);
        $connection->send('hello');
    }

    public function testControlSendsTheRequestedOpcode(): void
    {
        $server = $this->server();
        $server->expects('push')->with(42, '', WEBSOCKET_OPCODE_PING)->returns(true);

        $connection = new Connection($server, 42);
        $connection->control(WEBSOCKET_OPCODE_PING);
    }

    public function testCloseDisconnectsFd(): void
    {
        $server = $this->server();
        $server->expects('disconnect')->with(42)->returns(true);

        $connection = new Connection($server, 42);
        $connection->close();
    }

    public function testCloseWithMessageSendsThenDisconnects(): void
    {
        $server = $this->server();
        $server->expects('push')->with(42, 'goodbye', WEBSOCKET_OPCODE_TEXT)->returns(true);
        $server->expects('disconnect')->with(42)->returns(true);

        $connection = new Connection($server, 42);
        $connection->close('goodbye');
    }

    public function testClosedSocketsRejectFramesAndCanBeClosedAgain(): void
    {
        $server = Double::for(WebSocketServer::class)->strict();
        $server->expects('isEstablished')->with(42)->times(2)->returns(false);
        $connection = new Connection($server, 42);

        $this->assertThrows(fn () => $connection->send('hello'), WebSocketMessageException::class);
        $connection->close();
    }

    public function testCloseDisconnectsEvenWhenTheLastFrameFails(): void
    {
        $server = $this->server();
        $server->expects('push')->with(42, 'goodbye', WEBSOCKET_OPCODE_TEXT)->returns(false);
        $server->expects('disconnect')->with(42)->returns(true);

        $this->expectException(WebSocketMessageException::class);
        (new Connection($server, 42))->close('goodbye');
    }

    /**
     * Create a native server with an active WebSocket connection.
     */
    protected function server(): WebSocketServer&DoubleInterface
    {
        $server = Double::for(WebSocketServer::class)->strict();
        $server->allows('isEstablished')->with(42)->returns(true);

        return $server;
    }
}
