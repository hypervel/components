# WebSockets

- [Introduction](#introduction)
- [Server Configuration](#server-configuration)
- [Defining WebSocket Handlers](#defining-websocket-handlers)
    - [Connection Context](#connection-context)
- [Sending Messages](#sending-messages)
- [Validating Origins](#validating-origins)
- [Subprotocols](#subprotocols)
- [Events](#events)
- [Credits](#credits)

<a name="introduction"></a>
## Introduction

Hypervel's WebSocket Server package lets you handle native Swoole WebSocket connections using routes, middleware, service-container injection, and framework events.

For Laravel event broadcasting, Pusher-compatible clients, channels, presence, or multi-instance scaling, you should use [Hypervel Reverb](/docs/{{version}}/reverb). The lower-level WebSocket Server package is intended for applications that need to implement their own protocol.

<a name="server-configuration"></a>
## Server Configuration

To add a WebSocket listener, define another server in your application's [`config/server.php`](/docs/{{version}}/server#multiple-servers) file:

```php
use Hypervel\Foundation\Http\WebSocketKernel;
use Hypervel\Server\Event;
use Hypervel\Server\ServerInterface;

'servers' => [
    // Your application's HTTP server...

    [
        'name' => 'websocket',
        'type' => ServerInterface::SERVER_WEBSOCKET,
        'host' => env('WEBSOCKET_SERVER_HOST', '0.0.0.0'),
        'port' => (int) env('WEBSOCKET_SERVER_PORT', 8080),
        'sock_type' => SWOOLE_SOCK_TCP,
        'callbacks' => [
            Event::ON_HANDSHAKE => [WebSocketKernel::class, 'onHandshake'],
            Event::ON_MESSAGE => [WebSocketKernel::class, 'onMessage'],
            Event::ON_CLOSE => [WebSocketKernel::class, 'onClose'],
        ],
    ],
],
```

WebSocket handshakes are HTTP requests. They pass through your application's [global middleware](/docs/{{version}}/middleware#global-middleware), are matched against your application's routes, and run through the matched route's middleware. Register a class-based route for each WebSocket endpoint:

```php
use App\WebSockets\ChatSocket;
use Hypervel\Support\Facades\Route;
use Hypervel\WebSocketServer\Middleware\ValidateOrigin;

Route::get('/ws/chat', ChatSocket::class)
    ->middleware(ValidateOrigin::class);
```

The route's controller class becomes the handler for the connection. Closure routes cannot be used as WebSocket handlers. The `ValidateOrigin` middleware is discussed in the [validating origins](#validating-origins) documentation.

<a name="defining-websocket-handlers"></a>
## Defining WebSocket Handlers

A WebSocket handler may implement any of the `OnOpenInterface`, `OnMessageInterface`, and `OnCloseInterface` contracts it needs:

```php
<?php

namespace App\WebSockets;

use Hypervel\Contracts\Server\OnCloseInterface;
use Hypervel\Contracts\Server\OnMessageInterface;
use Hypervel\Contracts\Server\OnOpenInterface;
use Hypervel\Engine\WebSocket\Opcode;
use Hypervel\Http\Request as HttpRequest;
use Hypervel\WebSocketServer\Context;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Server;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server as WebSocketServer;
use Symfony\Component\HttpFoundation\Response;

class ChatSocket implements OnOpenInterface, OnMessageInterface, OnCloseInterface
{
    /**
     * Handle a regular HTTP request to the WebSocket route.
     */
    public function __invoke(HttpRequest $request): Response
    {
        return new Response('Upgrade Required', 426, [
            'Upgrade' => 'websocket',
        ]);
    }

    /**
     * Handle a new WebSocket connection.
     */
    public function onOpen(WebSocketServer $server, SwooleRequest $request): void
    {
        Context::set('room', $request->get['room'] ?? 'lobby');

        $server->push($request->fd, 'Connected', Opcode::TEXT);
    }

    /**
     * Handle an incoming WebSocket message.
     */
    public function onMessage(WebSocketServer $server, Frame $frame): void
    {
        $room = Context::get('room');

        $server->push($frame->fd, "[{$room}] {$frame->data}", Opcode::TEXT);
    }

    /**
     * Handle a closed WebSocket connection.
     */
    public function onClose(Server $server, int $fd, int $reactorId): void
    {
        // Release application resources owned by this connection...
    }
}
```

The handler's `__invoke` method handles ordinary HTTP requests because the route is also visible to your application's HTTP server. WebSocket handshakes run the global and route middleware but use the handler's lifecycle methods instead of invoking the controller.

Terminable middleware runs after `onOpen`, or after a rejected handshake response has been sent. [Deferred functions](/docs/{{version}}/helpers#deferred-functions) registered during the handshake or `onOpen` run after this cleanup. Functions deferred by `onMessage` or `onClose` run after the callback and its lifecycle events finish. They follow the usual success and `always()` rules; coroutine cancellation skips deferred work.

Handlers are resolved through the service container and normally live for the lifetime of a worker. Do not store connection-specific data on handler properties.

<a name="connection-context"></a>
### Connection Context

Use `Hypervel\WebSocketServer\Context` to store data for the current connection:

```php
Context::set('user_id', $user->id);

$userId = Context::get('user_id');

if (Context::has('user_id')) {
    Context::forget('user_id');
}
```

The `getOrSet` method stores a value only when the key does not exist, while `override` updates a value using a closure:

```php
$attempts = Context::getOrSet('attempts', 0);

Context::override('attempts', fn (?int $attempts): int => ($attempts ?? 0) + 1);
```

Context keys support dot notation. Hypervel releases all context for a connection after its close callback, including when the handler or an event listener throws.

The context is only available in a coroutine that belongs to the connection. A child coroutine does not inherit its parent's [coroutine context](/docs/{{version}}/coroutine-context) unless you copy it, so calling these methods there without copying throws a `RuntimeException`.

<a name="sending-messages"></a>
## Sending Messages

The Swoole server passed to `onOpen` and `onMessage` may be used to reply to the current connection. To send to a file descriptor from another service, inject `Hypervel\WebSocketServer\Sender`:

```php
use Hypervel\Engine\WebSocket\Opcode;
use Hypervel\WebSocketServer\Sender;
use RuntimeException;

class ConnectionNotifier
{
    public function __construct(
        protected Sender $sender,
    ) {
    }

    public function send(int $fd, string $message): void
    {
        if (! $this->sender->push($fd, $message, Opcode::TEXT)) {
            throw new RuntimeException('Unable to send the WebSocket message.');
        }
    }
}
```

The `push`, `pushFrame`, and `disconnect` methods return whether the local native operation succeeded. In Swoole BASE mode, a non-local send returns whether every cross-worker pipe message was accepted; it does not confirm that another worker delivered the message to the client.

<a name="validating-origins"></a>
## Validating Origins

Browsers do not apply the same-origin policy to WebSocket connections. A page on another site may open a connection to your application, and the browser may attach your application's cookies to the handshake. If an endpoint authenticates its visitors using cookies or sessions, you should assign the `ValidateOrigin` middleware to its route:

```php
use App\WebSockets\ChatSocket;
use Hypervel\Support\Facades\Route;
use Hypervel\WebSocketServer\Middleware\ValidateOrigin;

Route::get('/ws/chat', ChatSocket::class)
    ->middleware(['auth', ValidateOrigin::class]);
```

The middleware rejects a handshake with a `403` response unless its `Origin` header matches the scheme, host, and port of the request itself. Handshakes without an `Origin` header, such as those from clients that are not browsers, are allowed. If your application is served behind a load balancer or reverse proxy, you should [configure your trusted proxies](/docs/{{version}}/requests#configuring-trusted-proxies) so Hypervel can determine the scheme and host the visitor connected to.

If pages served from other origins should be able to connect, you may allow those origins using the middleware's `allow` method. You may pass `*` to allow every origin:

```php
Route::get('/ws/chat', ChatSocket::class)
    ->middleware(ValidateOrigin::allow('https://admin.example.com'));
```

<a name="subprotocols"></a>
## Subprotocols

Hypervel does not automatically select a WebSocket subprotocol from the values offered by the client. If your endpoint supports a subprotocol, select exactly one supported value in route middleware:

```php
<?php

namespace App\Http\Middleware;

use Closure;
use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SelectChatProtocol
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $offered = array_map(
            'trim',
            explode(',', $request->headers->get('Sec-WebSocket-Protocol', '')),
        );

        if (in_array('chat.v1', $offered, true)) {
            $response->headers->set('Sec-WebSocket-Protocol', 'chat.v1');
        }

        return $response;
    }
}
```

Attach the middleware to the WebSocket route in the usual way:

```php
Route::get('/ws/chat', ChatSocket::class)
    ->middleware(SelectChatProtocol::class);
```

<a name="events"></a>
## Events

Hypervel dispatches the following events for custom WebSocket connections:

- `Hypervel\WebSocketServer\Events\ConnectionOpening` is dispatched before handshake validation and routing. It provides the file descriptor, bridged HTTP request, and server name.
- `Hypervel\WebSocketServer\Events\ConnectionOpened` is dispatched after a successful handshake and before the handler's `onOpen` method. It provides the file descriptor, native request, and server name.
- `Hypervel\WebSocketServer\Events\MessageReceived` is dispatched before the handler's `onMessage` method. It provides the file descriptor, native frame, and server name.
- `Hypervel\WebSocketServer\Events\MessageHandled` is dispatched after the handler's `onMessage` method. It provides the file descriptor, native frame, server name, and any exception raised while handling the message.
- `Hypervel\WebSocketServer\Events\ConnectionClosing` is dispatched before the handler's `onClose` method. It provides the file descriptor, reactor ID, and server name.
- `Hypervel\WebSocketServer\Events\ConnectionClosed` is dispatched after the handler's `onClose` method. It provides the file descriptor, reactor ID, and server name.

You may listen for these events using Hypervel's normal [event listeners](/docs/{{version}}/events#registering-events-and-listeners).

<a name="credits"></a>
## Credits

Hypervel WebSocket Server began as a port of [Hyperf WebSocket Server](https://github.com/hyperf/hyperf/tree/master/src/websocket-server) and has been adapted for Hypervel's framework architecture and coroutine runtime.
