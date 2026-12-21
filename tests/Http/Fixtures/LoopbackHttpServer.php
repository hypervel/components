<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Fixtures;

use Closure;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;

use function count;
use function explode;
use function is_string;
use function preg_match;
use function str_contains;
use function strlen;

class LoopbackHttpServer
{
    /**
     * Create a new loopback HTTP server instance.
     */
    private function __construct(
        public readonly int $port,
        private readonly Channel $requests,
        private readonly Socket $server,
    ) {
    }

    /**
     * Start a coroutine HTTP listener on an ephemeral loopback port.
     *
     * Each request receives the next scripted response. The listener closes
     * after the last one or after two idle seconds.
     * A closure receives the client socket after the request is read. It runs in
     * the listener coroutine, so report results through channels rather than asserting there.
     *
     * @param list<array{status?: int, headers?: array<string, string>, body?: string, delay?: float}|Closure(Socket): void> $responses
     */
    public static function start(array $responses = [[]]): self
    {
        $server = new Socket(AF_INET, SOCK_STREAM, 0);

        if (! $server->bind('127.0.0.1', 0) || ! $server->listen()) {
            $server->close();

            throw new RuntimeException('The loopback HTTP server could not bind.');
        }

        $port = $server->getsockname()['port'];
        $requests = new Channel(count($responses));

        Coroutine::create(static function () use ($server, $requests, $responses): void {
            try {
                $index = 0;

                while (isset($responses[$index])) {
                    $client = $server->accept(2);

                    if ($client === false) {
                        return;
                    }

                    try {
                        $request = self::receiveRequest($client);

                        // libcurl can connect and close without sending a request when a rewind fails.
                        if ($request === '') {
                            continue;
                        }

                        $requests->push($request);
                        $response = $responses[$index++];

                        if ($response instanceof Closure) {
                            $response($client);

                            continue;
                        }

                        if (($response['delay'] ?? 0.0) > 0.0) {
                            Coroutine::sleep($response['delay']);
                        }

                        $client->sendAll(self::renderResponse($response));
                    } finally {
                        $client->close();
                    }
                }
            } finally {
                $server->close();
            }
        });

        return new self($port, $requests, $server);
    }

    /**
     * Stop accepting further loopback requests.
     */
    public function close(): void
    {
        $this->server->close();
    }

    /**
     * Return the next request the server received, or null when none arrived.
     */
    public function request(): ?string
    {
        $request = $this->requests->pop(2);

        return is_string($request) ? $request : null;
    }

    /**
     * Read one request head and its declared body.
     */
    private static function receiveRequest(Socket $client): string
    {
        $request = '';

        while (! str_contains($request, "\r\n\r\n")) {
            $chunk = $client->recv(timeout: 2);

            if ($chunk === false || $chunk === '') {
                return $request;
            }

            $request .= $chunk;
        }

        [$head, $body] = explode("\r\n\r\n", $request, 2);
        preg_match('/^Content-Length:[ \t]*(\d+)[ \t]*\r?$/mi', $head, $matches);
        $length = isset($matches[1]) ? (int) $matches[1] : 0;

        while (strlen($body) < $length) {
            $chunk = $client->recv(timeout: 2);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $body .= $chunk;
        }

        return $head . "\r\n\r\n" . $body;
    }

    /**
     * Render one scripted response.
     *
     * @param array{status?: int, headers?: array<string, string>, body?: string, delay?: float} $response
     */
    private static function renderResponse(array $response): string
    {
        $body = $response['body'] ?? 'OK';
        $head = 'HTTP/1.1 ' . ($response['status'] ?? 200) . " Loopback\r\n";

        foreach ($response['headers'] ?? [] as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }

        return $head
            . 'Content-Length: ' . strlen($body) . "\r\n"
            . "Connection: close\r\n\r\n"
            . $body;
    }
}
