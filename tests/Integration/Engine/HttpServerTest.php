<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Engine;

use Hypervel\Engine\Http\Client;
use Hypervel\Support\Json;
use Swoole\Coroutine\Http\Client as NativeClient;

use function uniqid;

/**
 * Integration tests for the HTTP Server.
 *
 * These tests require an HTTP server running on the configured host/port.
 */
class HttpServerTest extends EngineIntegrationTestCase
{
    /**
     * The HTTP server port for these tests.
     */
    protected int $serverPort = 19505;

    public function testHttpServerHelloWorld(): void
    {
        $client = new Client($this->getServerHost(), $this->getServerPort());
        $response = $client->request('GET', '/');
        $this->assertSame(200, $response->statusCode);
        $this->assertSame('Hello World.', $response->body);
    }

    public function testHttpServerReceived(): void
    {
        $client = new Client($this->getServerHost(), $this->getServerPort());
        $response = $client->request('POST', '/', contents: 'Hypervel');
        $this->assertSame(200, $response->statusCode);
        $this->assertSame('Received: Hypervel', $response->body);
    }

    public function testHttpServerCookies(): void
    {
        $client = new NativeClient($this->getServerHost(), $this->getServerPort());
        $id = uniqid();

        try {
            $client->setCookies(['key' => 'value']);
            $this->assertCookieExchange($client, 'id', $id, ['key' => 'value']);
            $this->assertCookieExchange($client, 'id2', uniqid(), ['key' => 'value', 'id' => $id]);
            $client->setCookies([]);
            $this->assertCookieExchange($client, 'id2', uniqid(), []);
        } finally {
            $client->close();
        }
    }

    /**
     * Check the cookies received by the server and the one it sends back.
     *
     * @param array<string, string> $expected
     */
    private function assertCookieExchange(NativeClient $client, string $name, string $value, array $expected): void
    {
        $this->assertTrue($client->post('/set-cookies', Json::encode([$name => $value])));
        $this->assertSame(200, $client->statusCode);
        $this->assertCount(1, $client->set_cookie_headers);
        $this->assertStringStartsWith($name . '=' . $value, $client->set_cookie_headers[0]);
        $this->assertSame($expected, Json::decode($client->body));
    }
}
