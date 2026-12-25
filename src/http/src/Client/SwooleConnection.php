<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\Exceptions\ChildTerminationTimeoutException;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Coroutine\Waiter;
use Hypervel\Engine\Coroutine;
use Hypervel\Engine\Exceptions\HttpClientException as EngineException;
use Hypervel\Engine\Http\Client;
use Hypervel\Engine\Http\RawResponse;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use Swoole\Timer;

use function ceil;
use function hrtime;

/**
 * Own a single HTTP/1.1 connection across sequential transfers.
 *
 * @internal
 */
class SwooleConnection
{
    public readonly Client $client;

    /** @var array<string, scalar> */
    public private(set) array $stats = [];

    /**
     * Create a lazy client for one origin and TLS configuration.
     *
     * @param array<string, bool|int|string> $tls
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly array $tls,
    ) {
        $this->client = new Client($host, $port, $tls !== [], $tls);
    }

    /**
     * Enforce one budget across connection setup, upload and response.
     */
    public function send(RequestInterface $request, string $contents, bool $decode, float $started, float $timeout, float $connectTimeout): RawResponse
    {
        // Child startup can time out before Engine resets the previous transfer's statistics.
        $this->stats = [];
        $method = $request->getMethod();
        $target = $request->getRequestTarget();
        $headers = $request->getHeaders();
        $client = $this->client;
        $connectExpired = false;

        try {
            if ($timeout === 0.0 && $connectTimeout === 0.0) {
                $client->set(['timeout' => 0, 'connect_timeout' => 0, 'body_decompression' => $decode]);

                return $this->exchange($method, $target, $headers, $contents);
            }

            $deadline = $timeout > 0 ? $started + $timeout : null;
            $connectDeadline = $connectTimeout > 0 && ($timeout === 0.0 || $connectTimeout < $timeout)
                ? $started + $connectTimeout
                : null;
            $exchange = function () use ($client, $method, $target, $headers, $contents, $decode, $deadline, $connectDeadline, &$connectExpired): RawResponse {
                $now = hrtime(true) / 1e9;
                $remaining = $deadline === null ? 0 : $deadline - $now;
                $connect = $connectDeadline === null ? $remaining : $connectDeadline - $now;
                if (($deadline !== null && $remaining <= 0) || ($connectDeadline !== null && $connect <= 0)) {
                    throw new WaitTimeoutException('HTTP connection deadline expired.');
                }

                $client->set(['timeout' => $remaining, 'connect_timeout' => $connect, 'body_decompression' => $decode]);
                if ($connectDeadline === null) {
                    return $this->exchange($method, $target, $headers, $contents);
                }

                // Even a warm client may reconnect during execute(). Native connect_timeout
                // applies separately to DNS, TCP and TLS, so also bound the whole handshake.
                $child = Coroutine::id();
                $timer = Timer::after((int) ceil($connect * 1000), static function () use ($client, $child, &$connectExpired): void {
                    if (! $client->isConnected()) {
                        $connectExpired = true;
                        Coroutine::cancelById($child, throwException: true);
                    }
                });

                try {
                    return $this->exchange($method, $target, $headers, $contents);
                } finally {
                    Timer::clear($timer);
                }
            };

            $remaining = $deadline === null ? -1 : $deadline - hrtime(true) / 1e9;
            if ($deadline !== null && $remaining <= 0) {
                throw new ConnectTimeoutException('HTTP connection timed out.', $request);
            }

            $response = (new Waiter)->wait($exchange, timeout: $remaining, waitForChildTermination: true);
            if ($deadline !== null && hrtime(true) / 1e9 >= $deadline) {
                throw new NetworkTimeoutException('HTTP transfer timed out.', $request);
            }

            return $response;
        } catch (ChildCancellationException $exception) {
            if (! $connectExpired) {
                throw $exception;
            }

            throw new ConnectTimeoutException('HTTP connection timed out.', $request, $exception);
        } catch (ChildTerminationTimeoutException $exception) {
            throw $exception;
        } catch (WaitTimeoutException|EngineException $exception) {
            throw $this->networkFailure($request, $exception);
        }
    }

    /**
     * Capture the current attempt's evidence even if the native wait is canceled.
     *
     * @param array<string, string[]> $headers
     */
    private function exchange(string $method, string $target, #[SensitiveParameter] array $headers, string $contents): RawResponse
    {
        try {
            return $this->client->request($method, $target, $headers, $contents);
        } finally {
            $this->stats = $this->client->getStats();
        }
    }

    /**
     * Classify the failure using this exchange's evidence, even after native cleanup.
     */
    private function networkFailure(RequestInterface $request, WaitTimeoutException|EngineException $exception): NetworkException
    {
        if ($exception instanceof WaitTimeoutException) {
            return isset($this->stats['pretransfer_time'])
                ? new NetworkTimeoutException('HTTP transfer timed out.', $request, $exception)
                : new ConnectTimeoutException('HTTP connection timed out.', $request, $exception);
        }

        $status = $this->stats['failure_status'] ?? null;
        $timedOut = $exception->getCode() === SOCKET_ETIMEDOUT || $exception->getCode() === SWOOLE_ERROR_DNSLOOKUP_RESOLVE_TIMEOUT;
        $type = match (true) {
            $status === SWOOLE_HTTP_CLIENT_ESTATUS_CONNECT_FAILED => $timedOut ? ConnectTimeoutException::class : ConnectException::class,
            $timedOut || $status === SWOOLE_HTTP_CLIENT_ESTATUS_REQUEST_TIMEOUT => NetworkTimeoutException::class,
            default => NetworkException::class,
        };

        return new $type($exception->getMessage(), $request, $exception);
    }
}
