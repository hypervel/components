<?php

declare(strict_types=1);

namespace Hypervel\WebSocketServer;

use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Server\OnCloseInterface;
use Hypervel\Contracts\Server\OnMessageInterface;
use Hypervel\Contracts\Server\OnOpenInterface;
use Hypervel\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function class_exists;
use function is_a;

class HandshakeHandler
{
    public function __construct(
        protected Container $container,
    ) {
    }

    /**
     * Build the WebSocket handshake response for a matched route.
     *
     * Validates that the matched route's controller is a WebSocket handler
     * (it serves the subsequent onOpen/onMessage/onClose callbacks), then
     * builds the 101 Switching Protocols response with the required
     * WebSocket headers.
     */
    public function handleHandshake(Request $request): Response
    {
        $route = $request->route();
        // @phpstan-ignore method.nonObject (the handshake matched a route)
        $controller = $route->getControllerClass();

        if ($controller === null) {
            throw new NotFoundHttpException;
        }

        if (! class_exists($controller)) {
            throw new RuntimeException('WebSocket handler not found.');
        }

        // Handshakes match against every application route, so an ordinary HTTP controller must not be upgraded.
        if (! is_a($controller, OnOpenInterface::class, true)
            && ! is_a($controller, OnMessageInterface::class, true)
            && ! is_a($controller, OnCloseInterface::class, true)) {
            throw new NotFoundHttpException;
        }

        $security = $this->container->make(Security::class);

        $key = $request->headers->get(Security::SEC_WEBSOCKET_KEY);

        // @phpstan-ignore argument.type (the server validated the key before routing)
        return new Response('', 101, $security->handshakeHeaders($key));
    }
}
