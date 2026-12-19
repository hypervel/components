<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Client;

use GuzzleHttp\Exception\NetworkTimeoutException;
use Hypervel\Http\Client\ConnectionException;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\HttpTransport;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

use function str_contains;
use function str_replace;
use function trim;
use function usleep;

class SwooleTlsTest extends TestCase
{
    private const string TLS = __DIR__ . '/../../Integration/HttpServer/Fixtures/Tls/';

    private ?Process $server = null;

    /**
     * Stop the process while the coroutine's process hooks are still active.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->server?->stop(0);
    }

    #[TestWith(['127.0.0.1'])]
    #[TestWith(['localhost'])]
    public function testTrustsThePeerAndHonorsBothProtocolBounds(string $host): void
    {
        $url = str_replace('127.0.0.1', $host, $this->startServer());
        $factory = $this->factory($url);
        try {
            $this->assertSame('TLSv1.3', $factory->connection('api')->get('/')->body());
            $this->assertSame('TLSv1.2', $factory->connection('api')->withOptions([
                'crypto_method_max' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            ])->get('/')->body());
            $this->assertSame('TLSv1.3', $factory->connection('api')->withOptions([
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ])->get('/')->body());
        } finally {
            $factory->forgetConnectionHandlers();
        }
    }

    public function testRejectsAPeerBelowTheMinimumTlsVersion(): void
    {
        $factory = $this->factory($this->startServer('tls12'));
        try {
            $this->assertSame('TLSv1.2', $factory->connection('api')->get('/')->body());

            $this->expectException(ConnectionException::class);
            $factory->connection('api')->withOptions([
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ])->get('/');
        } finally {
            $factory->forgetConnectionHandlers();
        }
    }

    #[TestWith(['wrong-name'])]
    #[TestWith(['untrusted'])]
    public function testVerificationIsOnlyDisabledExplicitly(string $mode): void
    {
        $factory = $this->factory($this->startServer($mode));
        try {
            $this->assertSame(200, $factory->connection('api')->withoutVerifying()->get('/')->status());
            $this->expectException(ConnectionException::class);
            $factory->connection('api')->withOptions(['verify' => $mode === 'untrusted' ? true : self::TLS . 'ca.crt'])->get('/');
        } finally {
            $factory->forgetConnectionHandlers();
        }
    }

    public function testMutualTlsUsesTheConfiguredCertificateAndKey(): void
    {
        $factory = $this->factory($this->startServer('mutual'));
        try {
            $response = $factory->connection('api')->withOptions([
                'cert' => self::TLS . 'client.crt', 'ssl_key' => self::TLS . 'client.key',
            ])->get('/');
            $this->assertSame(200, $response->status());

            $this->expectException(ConnectionException::class);
            $factory->connection('api')->get('/');
        } finally {
            $factory->forgetConnectionHandlers();
        }
    }

    public function testAReconnectAndResponseShareOneDeadline(): void
    {
        $factory = $this->factory($this->startServer('reconnect'));
        try {
            $this->assertSame(200, $factory->connection('api')->get('/')->status());
            usleep(20000);
            try {
                $factory->connection('api')->timeout(0.32)->get('/slow');
                $this->fail('Expected the combined deadline to expire during receive.');
            } catch (ConnectionException $exception) {
                $this->assertInstanceOf(NetworkTimeoutException::class, $exception->getPrevious());
            }
        } finally {
            $factory->forgetConnectionHandlers();
        }
    }

    /**
     * Register a native client that trusts the test CA.
     */
    private function factory(string $url): Factory
    {
        return (new Factory)->registerConnection('api', [
            'transport' => HttpTransport::Swoole, 'base_uri' => $url, 'proxy' => '',
            'verify' => self::TLS . 'ca.crt', 'timeout' => 2,
        ]);
    }

    /**
     * Start an independent TLS peer on a free loopback port.
     */
    private function startServer(string $mode = 'normal'): string
    {
        $this->server = new Process([PHP_BINARY, __DIR__ . '/../Fixtures/tls-transport.php', $mode]);
        $this->server->setTimeout(8);
        $this->server->start();
        $this->assertTrue($this->server->waitUntil(static fn (string $type, string $data): bool => $type === Process::OUT && str_contains($data, "\n")), $this->server->getErrorOutput());

        return 'https://' . trim($this->server->getOutput());
    }
}
