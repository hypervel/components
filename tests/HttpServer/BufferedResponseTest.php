<?php

declare(strict_types=1);

namespace Hypervel\Tests\HttpServer;

use Closure;
use GuzzleHttp\Psr7\Message;
use Hypervel\Tests\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Process\Process;

use function curl_error;
use function curl_exec;
use function curl_init;
use function curl_setopt_array;
use function defined;
use function explode;
use function fclose;
use function file_get_contents;
use function fwrite;
use function gzdecode;
use function gzencode;
use function hash;
use function preg_match;
use function str_repeat;
use function stream_get_contents;
use function stream_get_meta_data;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function substr;

class BufferedResponseTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testDefaultServerSettingsDeliverLargeBufferedResponses(): void
    {
        $this->withServer(function (int $port, Process $server): void {
            $client = stream_socket_client('tcp://127.0.0.1:' . $port, $error, $message, 3);
            $this->assertIsResource($client, $message);

            try {
                stream_set_timeout($client, 3);
                fwrite($client, "GET / HTTP/1.1\r\nHost: localhost\r\nAccept-Encoding: identity\r\nConnection: close\r\n\r\n");
                $response = stream_get_contents($client);
                $this->assertFalse(stream_get_meta_data($client)['timed_out'], 'The response did not finish.');
            } finally {
                fclose($client);
            }

            [$headers, $body] = explode("\r\n\r\n", $response, 2);
            $this->assertStringStartsWith('HTTP/1.1 200 ', $headers);
            $this->assertMatchesRegularExpression('/\r\nContent-Length: 3000000(?:\r\n|$)/i', $headers);
            $this->assertSame(3000000, strlen($body), $server->getErrorOutput());
            $this->assertSame(hash('xxh128', str_repeat('0123456789', 300000)), hash('xxh128', $body));
        });
    }

    /**
     * Check the bytes sent before any client-side decompression.
     */
    private function request(int $port, int $version, string $path, string $encoding = 'gzip'): ResponseInterface
    {
        $client = curl_init("http://127.0.0.1:{$port}/{$path}");
        curl_setopt_array($client, [
            CURLOPT_HTTP_VERSION => $version,
            CURLOPT_HTTPHEADER => ["Accept-Encoding: {$encoding}"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 3,
        ]);

        $result = curl_exec($client);
        $this->assertIsString($result, curl_error($client));
        $response = Message::parseResponse($result);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($version === CURL_HTTP_VERSION_1_1 ? '1.1' : '2', $response->getProtocolVersion());

        return $response;
    }

    public function testCompressionPreservesResponseBodiesAndHeaders(): void
    {
        if (! defined('SWOOLE_HAVE_ZLIB')) {
            $this->markTestSkipped('Swoole was not compiled with zlib support.');
        }

        $this->withServer(function (int $port): void {
            $body = str_repeat('0123456789', 10);

            foreach ([CURL_HTTP_VERSION_1_1, CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE] as $version) {
                $compressed = $this->request($port, $version, 'buffered');
                $encoded = (string) $compressed->getBody();
                $this->assertSame('gzip', $compressed->getHeaderLine('Content-Encoding'));
                $this->assertSame((string) strlen($encoded), $compressed->getHeaderLine('Content-Length'));
                $this->assertSame($body, gzdecode($encoded));

                $identity = $this->request($port, $version, 'buffered', 'identity');
                $this->assertSame($body, (string) $identity->getBody());
                $this->assertFalse($identity->hasHeader('Content-Encoding'));

                foreach ([$compressed, $identity] as $response) {
                    $this->assertStringContainsString('Origin', $response->getHeaderLine('Vary'));
                    $this->assertStringContainsString('Accept-Encoding', $response->getHeaderLine('Vary'));
                }

                $preencoded = $this->request($port, $version, 'encoded');
                $this->assertSame('gzip', $preencoded->getHeaderLine('Content-Encoding'));
                $this->assertSame(gzencode($body, 0), (string) $preencoded->getBody());

                foreach ([
                    'short' => substr($body, 1),
                    'stream' => $body,
                    'file' => file_get_contents(__DIR__ . '/Fixtures/buffered-response-server.php'),
                ] as $path => $expected) {
                    $response = $this->request($port, $version, $path);
                    $this->assertFalse($response->hasHeader('Content-Encoding'));
                    $this->assertSame($expected, (string) $response->getBody());
                }
            }
        }, ['SERVER_HTTP_COMPRESSION' => 'true', 'SERVER_HTTP2' => 'true']);
    }

    /**
     * Run the test against an isolated HTTP server.
     *
     * @param array<string, string> $environment
     */
    private function withServer(Closure $test, array $environment = []): void
    {
        $server = new Process([PHP_BINARY, __DIR__ . '/Fixtures/buffered-response-server.php'], env: $environment);
        $server->setTimeout(10);
        $serverProcessId = null;

        try {
            $server->start();
            $serverProcessId = $server->getPid();
            $ready = $server->waitUntil(static fn (): bool => preg_match('/READY (\d+)\n/', $server->getOutput()) === 1);
            $this->assertTrue($ready, $server->getOutput() . $server->getErrorOutput());
            preg_match('/READY (\d+)\n/', $server->getOutput(), $matches);

            $test((int) $matches[1], $server);
        } finally {
            if ($serverProcessId !== null) {
                // The fixture owns its process group, including every Swoole child.
                posix_kill(-$serverProcessId, SIGKILL);
            }

            $server->stop(0);
        }
    }
}
