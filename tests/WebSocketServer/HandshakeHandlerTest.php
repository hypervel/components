<?php

declare(strict_types=1);

namespace Hypervel\Tests\WebSocketServer;

use Hypervel\Container\Container;
use Hypervel\Contracts\Server\OnCloseInterface;
use Hypervel\Http\Request;
use Hypervel\Routing\Route;
use Hypervel\Tests\TestCase;
use Hypervel\Tests\WebSocketServer\Fixtures\WebSocketMessageStub;
use Hypervel\Tests\WebSocketServer\Fixtures\WebSocketStub;
use Hypervel\WebSocketServer\HandshakeHandler;
use Hypervel\WebSocketServer\Security;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Swoole\Server as SwooleServer;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class HandshakeHandlerTest extends TestCase
{
    public function testBuildsHandshakeWithoutImplicitlySelectingAProtocol(): void
    {
        $handler = new HandshakeHandler(new Container);
        $request = $this->request(WebSocketStub::class);
        $request->headers = new HeaderBag([
            Security::SEC_WEBSOCKET_KEY => 'dGhlIHNhbXBsZSBub25jZQ==',
            Security::SEC_WEBSOCKET_PROTOCOL => 'chat, superchat',
        ]);

        $response = $handler->handleHandshake($request);

        $this->assertSame(101, $response->getStatusCode());
        $this->assertSame('websocket', $response->headers->get('Upgrade'));
        $this->assertFalse($response->headers->has(Security::SEC_WEBSOCKET_PROTOCOL));
    }

    public function testMissingHandlerIsAServerConfigurationFailure(): void
    {
        $handler = new HandshakeHandler(new Container);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('WebSocket handler not found.');

        $handler->handleHandshake($this->request('MissingWebSocketHandler'));
    }

    public function testOrdinaryControllerRouteIsNotUpgraded(): void
    {
        $handler = new HandshakeHandler(new Container);

        $this->expectException(NotFoundHttpException::class);

        $handler->handleHandshake($this->request(HandshakeHandlerTestHttpController::class));
    }

    public function testClosureRouteIsNotUpgraded(): void
    {
        $handler = new HandshakeHandler(new Container);
        $route = new Route('GET', '/', ['uses' => fn (): string => 'ok']);
        $request = Request::create('/');
        $request->setRouteResolver(fn (): Route => $route);

        $this->expectException(NotFoundHttpException::class);

        $handler->handleHandshake($request);
    }

    #[DataProvider('handlerClasses')]
    public function testHandlerImplementingAnyLifecycleContractIsUpgraded(string $controller): void
    {
        $handler = new HandshakeHandler(new Container);

        $this->assertSame(101, $handler->handleHandshake($this->request($controller))->getStatusCode());
    }

    /**
     * Get a handler class for each lifecycle contract.
     *
     * @return array<string, array{class-string}>
     */
    public static function handlerClasses(): array
    {
        return [
            'open' => [WebSocketStub::class],
            'message' => [WebSocketMessageStub::class],
            'close' => [HandshakeHandlerTestCloseOnlyHandler::class],
        ];
    }

    /**
     * Create a request with the given route controller.
     *
     * @param class-string|string $controller
     */
    protected function request(string $controller): Request
    {
        $route = new Route('GET', '/', ['uses' => $controller . '@onOpen']);
        $request = Request::create('/');
        $request->setRouteResolver(fn (): Route => $route);
        $request->headers = new HeaderBag([
            Security::SEC_WEBSOCKET_KEY => 'dGhlIHNhbXBsZSBub25jZQ==',
        ]);

        return $request;
    }
}

class HandshakeHandlerTestHttpController
{
    /**
     * Handle an ordinary HTTP request.
     */
    public function __invoke(): string
    {
        return 'ok';
    }
}

class HandshakeHandlerTestCloseOnlyHandler implements OnCloseInterface
{
    /**
     * Handle a connection close event.
     */
    public function onClose(SwooleServer $server, int $fd, int $reactorId): void
    {
    }
}
