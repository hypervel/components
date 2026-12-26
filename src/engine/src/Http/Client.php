<?php

declare(strict_types=1);

namespace Hypervel\Engine\Http;

use Hypervel\Contracts\Engine\Http\ClientInterface;
use Hypervel\Engine\Coroutine;
use Hypervel\Engine\Exceptions\HttpClientException;
use Hypervel\Engine\Exceptions\RunningInNonCoroutineException;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Http\Client as NativeClient;
use Swoole\Exception as SwooleException;

use function array_first;
use function count;
use function explode;
use function hrtime;
use function implode;
use function is_array;
use function is_bool;
use function is_file;
use function is_finite;
use function is_float;
use function is_int;
use function is_readable;
use function is_string;
use function rtrim;
use function strcasecmp;
use function strlen;

class Client implements ClientInterface
{
    private const int TLS_PROTOCOLS = SWOOLE_SSL_TLSv1 | SWOOLE_SSL_TLSv1_1 | SWOOLE_SSL_TLSv1_2 | SWOOLE_SSL_TLSv1_3;

    private readonly NativeClient $client;

    private bool $busy = false;

    /** @var array<string, scalar> */
    private array $stats = [];

    /**
     * Create a client that connects on the first request.
     *
     * @param array<string, mixed> $settings
     */
    public function __construct(string $host, int $port = 0, bool $ssl = false, array $settings = [])
    {
        if ($host === '' || $port < 0 || $port > 65535) {
            throw new InvalidArgumentException('Provide an HTTP host and a port between 0 and 65535.');
        }

        foreach ($settings as $name => $value) {
            $valid = match ($name) {
                'ssl_verify_peer', 'ssl_verify_host' => is_bool($value),
                'ssl_host_name' => is_string($value) && $value !== '',
                'ssl_cafile', 'ssl_cert_file', 'ssl_key_file' => is_string($value) && is_file($value) && is_readable($value),
                'ssl_protocols' => is_int($value) && $value !== 0 && ($value & ~self::TLS_PROTOCOLS) === 0,
                default => false,
            };

            if (! $ssl || ! $valid) {
                throw new InvalidArgumentException("Invalid HTTP client TLS setting [{$name}].");
            }
        }

        if (isset($settings['ssl_cert_file']) !== isset($settings['ssl_key_file'])) {
            throw new InvalidArgumentException('Provide both ssl_cert_file and ssl_key_file for mutual TLS.');
        }

        $this->client = new NativeClient($host, $port, $ssl);
        $this->client->set($settings + [
            'keep_alive' => true,
            'http_compression' => false,
            'collect_stats' => true,
            'max_retries' => 0,
        ]);
    }

    /**
     * Keep the native socket and its busy flag on the same instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Replace the transfer settings without changing the connection identity.
     *
     * @param array<string, mixed> $settings
     */
    public function set(array $settings): void
    {
        $this->ensureIdle();

        foreach ($settings as $name => $value) {
            if ($name === 'body_decompression' && is_bool($value)) {
                continue;
            }

            if (($name !== 'connect_timeout' && $name !== 'timeout')
                || (! is_int($value) && ! is_float($value)) || ! is_finite($value) || $value < 0) {
                throw new InvalidArgumentException("Invalid HTTP transfer setting [{$name}].");
            }

            // Swoole uses zero for its default timeout and a negative value for no limit.
            if ($value === 0 || $value === 0.0) {
                $settings[$name] = -1;
            }
        }

        $this->client->set($settings + [
            'connect_timeout' => 0,
            'timeout' => 0,
            'body_decompression' => true,
        ]);
    }

    /**
     * Send an HTTP request.
     */
    public function request(string $method = 'GET', string $path = '/', #[SensitiveParameter] array $headers = [], string $contents = '', string $version = '1.1'): RawResponse
    {
        $this->ensureIdle();
        if (Coroutine::id() < 0) {
            throw new RunningInNonCoroutineException('HTTP requests require an active coroutine.');
        }
        if ($version !== '1.1') {
            throw new InvalidArgumentException('The HTTP client only sends HTTP/1.1 requests.');
        }

        $headers = $this->encodeHeaders($headers);
        $client = $this->client;
        $this->busy = true;
        $this->stats = [];
        $complete = false;

        try {
            $client->setMethod($method);
            $client->setHeaders($headers);
            if ($contents !== '') {
                $client->setData($contents);
            }

            if (! $client->execute($path)) {
                $this->throwFailure($client->errCode, $client->errMsg);
            }

            $headers = $client->headers ?? [];
            $body = $client->body;
            if ($client->statusCode === 101) {
                $body = '';
                $client->close();
            } elseif (isset($headers['content-type']) && $this->isEventStream($method, $headers)) {
                $body = $this->readEventStream();
                $client->close();
            }

            $complete = true;

            return new RawResponse(
                $client->statusCode,
                $this->decodeHeaders($headers),
                $body,
                // @phpstan-ignore offsetAccess.notFound (a completed request has its stats)
                $client->stats['http_version'] === 1 ? '1.0' : '1.1',
            );
        } catch (SwooleException $exception) {
            $this->throwFailure($exception->getCode(), $exception->getMessage(), $exception);
        } finally {
            $this->stats = $client->stats ?? [];
            if (! $complete) {
                if ($client->statusCode < 0) {
                    $this->stats['failure_status'] = $client->statusCode;
                }
                $client->close();
            }

            // On Swoole 6.3.2 an empty string body adds Content-Length and an empty jar sends a Cookie header.
            $client->requestMethod = $client->requestHeaders = $client->requestBody = $client->cookies = null;
            $client->headers = $client->set_cookie_headers = $client->stats = null;
            $client->statusCode = 0;
            $client->body = '';
            $this->busy = false;
        }
    }

    /**
     * Return the statistics from the last transfer.
     *
     * @return array<string, scalar>
     */
    public function getStats(): array
    {
        return $this->stats;
    }

    /**
     * Determine if the client has a connected socket.
     */
    public function isConnected(): bool
    {
        return $this->client->connected;
    }

    /**
     * Close the connection.
     */
    public function close(): void
    {
        $this->ensureIdle();
        if ($this->client->connected) {
            $this->client->close();
        }
    }

    /**
     * Prevent another coroutine from changing an in-flight request.
     */
    private function ensureIdle(): void
    {
        if ($this->busy) {
            throw new LogicException('The HTTP client is already handling a request.');
        }
    }

    /**
     * Match Swoole's handoff_event_stream(), which leaves the body on the socket.
     *
     * @param array<string, string|string[]> $headers
     */
    private function isEventStream(string $method, array $headers): bool
    {
        $type = $headers['content-type'];
        $encoding = $headers['content-encoding'] ?? '';

        return $this->client->statusCode === 200 && strcasecmp($method, 'HEAD') !== 0
            && ! isset($headers['content-length']) && ! isset($headers['transfer-encoding'])
            && is_string($type) && strcasecmp(rtrim(explode(';', $type, 2)[0], " \t"), 'text/event-stream') === 0
            && is_string($encoding) && ($encoding === '' || strcasecmp($encoding, 'identity') === 0);
    }

    /**
     * Include any bytes Swoole read alongside the event stream's headers.
     */
    private function readEventStream(): string
    {
        $socket = $this->client->socket;
        $body = '';
        $started = hrtime(true);
        try {
            // @phpstan-ignore method.nonObject (the stream is read while the client is connected)
            while (($chunk = $socket->recvWithBuffer()) !== '') {
                if ($chunk === false) {
                    // @phpstan-ignore property.nonObject (the stream is read while the client is connected), property.nonObject (the stream is read while the client is connected)
                    $this->throwFailure($socket->errCode, $socket->errMsg);
                }
                $body .= $chunk;
            }

            return $body;
        } finally {
            // Swoole stops accounting for the response when it hands off the socket.
            // @phpstan-ignore offsetAccess.notFound (a completed request has its stats)
            $this->client->stats['total_time'] += (hrtime(true) - $started) / 1e9;
            $this->client->stats['size_download'] = strlen($body);
        }
    }

    /**
     * Preserve cancellation and the native error before closing the socket.
     */
    private function throwFailure(int $code, string $message, ?SwooleException $previous = null): never
    {
        if (($code === SOCKET_ECANCELED || $code === SWOOLE_ERROR_CO_CANCELED) && Coroutine::isCanceled()) {
            throw new CanceledException($message, $code, $previous);
        }

        throw new HttpClientException($message, $code, $previous);
    }

    /**
     * Decode headers from Swoole format to standard format.
     *
     * @param array<string, string|string[]> $headers
     * @return array<string, string[]>
     */
    private function decodeHeaders(array $headers): array
    {
        $decoded = [];

        foreach ($headers as $name => $header) {
            $decoded[$name] = is_array($header) ? $header : [$header];
        }

        return $decoded;
    }

    /**
     * Encode headers for Swoole (does not support two-dimensional arrays).
     *
     * @param array<string, string|string[]> $headers
     * @return array<string, string>
     */
    private function encodeHeaders(#[SensitiveParameter] array $headers): array
    {
        $result = [];
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Host') === 0) {
                $name = 'Host';
            }
            if (is_array($value)) {
                if (count($value) === 1) {
                    $value = array_first($value);
                } elseif (strcasecmp($name, 'Cookie') === 0) {
                    $value = implode('; ', $value);
                } else {
                    throw new InvalidArgumentException("The HTTP client requires a single value for [{$name}].");
                }
            }
            $result[$name] = $value;
        }

        return $result;
    }
}
