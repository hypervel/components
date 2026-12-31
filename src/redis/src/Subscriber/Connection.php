<?php

declare(strict_types=1);

namespace Hypervel\Redis\Subscriber;

use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisEndpoint;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Redis\Subscriber\Exceptions\ServerException;
use Hypervel\Redis\Subscriber\Exceptions\SocketException;
use SensitiveParameter;

use function fgets;
use function fread;
use function fwrite;
use function in_array;
use function is_resource;
use function ltrim;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function stream_context_create;
use function stream_socket_client;
use function strlen;
use function strtolower;
use function substr;

class Connection
{
    /**
     * The subscriber stream.
     *
     * @var null|resource
     */
    protected mixed $stream = null;

    protected bool $closed = false;

    /**
     * Create a new Redis subscriber connection.
     *
     * @param array<string, mixed> $context
     */
    public function __construct(
        #[SensitiveParameter]
        string $host = '',
        int $port = 6379,
        float $timeout = 5.0,
        ?string $scheme = null,
        #[SensitiveParameter]
        array $context = [],
    ) {
        RedisRequirements::ensureClientSupported();
        $endpoint = $this->endpoint($host, $port, $scheme, $context);
        RedisConfig::validateContext($context);
        $streamContext = stream_context_create($context === [] ? [] : ['ssl' => $context]);
        $errorCode = 0;
        $errorMessage = '';
        $stream = @stream_socket_client(
            $endpoint,
            $errorCode,
            $errorMessage,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $streamContext,
        );

        if ($stream === false) {
            throw new SocketException(sprintf(
                'Failed to connect to Redis subscriber endpoint [%s]: [%d] %s.',
                $endpoint,
                $errorCode,
                $errorMessage,
            ));
        }

        $this->stream = $stream;
    }

    /**
     * Send a complete command to Redis.
     */
    public function send(#[SensitiveParameter] string $data): bool
    {
        $written = 0;
        $length = strlen($data);

        while ($written < $length) {
            $bytes = @fwrite($this->stream(), substr($data, $written));

            if ($bytes === false || $bytes === 0) {
                throw new SocketException(
                    'Failed to send data to the Redis subscriber socket.'
                );
            }

            $written += $bytes;
        }

        return true;
    }

    /**
     * Receive and decode one RESP2 value.
     */
    public function receive(): mixed
    {
        $line = $this->readLine();
        $prefix = $line[0] ?? throw new SocketException(
            'Received an empty Redis response.'
        );
        $value = substr($line, 1);

        return match ($prefix) {
            '+' => $value,
            '-' => throw new ServerException($value),
            ':' => $this->parseInteger($value),
            '$' => $this->readBulk($this->parseInteger($value)),
            '*' => $this->readArray($this->parseInteger($value)),
            default => throw new SocketException(
                "Unsupported Redis response type [{$prefix}]."
            ),
        };
    }

    /**
     * Close the Redis subscriber connection.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $stream = $this->stream;
        $this->stream = null;

        if (is_resource($stream) && ! fclose($stream)) {
            throw new SocketException('Failed to close the Redis subscriber socket.');
        }
    }

    /**
     * Build the stream endpoint.
     *
     * @param array<string, mixed> $context
     */
    private function endpoint(
        #[SensitiveParameter]
        string $host,
        int $port,
        ?string $scheme,
        #[SensitiveParameter]
        array $context,
    ): string {
        if ($host === '') {
            throw new SocketException('Redis subscriber host must be a non-empty string.');
        }

        $scheme = $scheme === null ? null : strtolower($scheme);
        if (str_starts_with(strtolower($host), 'unix://')) {
            $host = substr($host, strlen('unix://'));
            if (! str_starts_with($host, '/')) {
                throw new SocketException('A Redis Unix socket endpoint must contain an absolute path.');
            }
        }

        if (str_starts_with($host, '/')) {
            if ($scheme !== null && $scheme !== 'unix') {
                throw new SocketException('A Redis Unix socket path cannot use a non-Unix scheme.');
            }

            return 'unix://' . $host;
        }

        if (str_contains($host, '://')) {
            $node = RedisEndpoint::tryParseNode($host, $port);
            if ($node === null) {
                throw new SocketException('A Redis subscriber endpoint cannot contain credentials, a path, a query, or a fragment. Use port 1 to 65535. IPv6 endpoints must use bracketed IPv6 addresses.');
            }

            if ($scheme !== null && $scheme !== $node['scheme']) {
                throw new SocketException('The scheme configured in the Redis subscriber host must match the scheme option.');
            }

            $scheme = $node['scheme'];
            $host = $node['host'];
            $port = $node['port'];
        } else {
            $host = RedisEndpoint::tryParseHost($host)
                ?? throw new SocketException('A Redis subscriber host cannot contain credentials or a path. For TCP and TLS, pass the port separately.');
            if (RedisEndpoint::tryParsePort($port) === null) {
                throw new SocketException('The Redis subscriber port must be an integer from 1 to 65535.');
            }
        }

        // PhpRedis selects TLS for a non-empty stream context unless explicitly overridden.
        $scheme ??= $context === [] ? 'tcp' : 'tls';
        if (! in_array($scheme, ['tcp', 'tls'], true)) {
            throw new SocketException('Unsupported Redis subscriber scheme. Use tcp or tls.');
        }

        return "{$scheme}://{$host}:{$port}";
    }

    /**
     * Get the open subscriber stream.
     *
     * @return resource
     */
    private function stream(): mixed
    {
        return $this->stream ?? throw new SocketException('The Redis subscriber socket is closed.');
    }

    /**
     * Read one complete RESP line.
     */
    private function readLine(): string
    {
        $line = fgets($this->stream());

        if ($line === false) {
            throw new SocketException('Failed to read from the Redis subscriber socket.');
        }

        if (! str_ends_with($line, Constants::CRLF)) {
            throw new SocketException('Received an incomplete Redis response line.');
        }

        return substr($line, 0, -strlen(Constants::CRLF));
    }

    /**
     * Read an exact number of bytes.
     */
    private function readExact(int $length): string
    {
        $result = '';

        while (($remaining = $length - strlen($result)) > 0) {
            $chunk = fread($this->stream(), $remaining);

            if ($chunk === false || $chunk === '') {
                throw new SocketException(
                    'Failed to read the complete Redis response payload.'
                );
            }

            $result .= $chunk;
        }

        return $result;
    }

    /**
     * Parse an exact native integer.
     */
    private function parseInteger(string $value): int
    {
        if (preg_match('/^[+-]?\d+\z/', $value) !== 1) {
            throw new SocketException("Invalid Redis integer [{$value}].");
        }

        $negative = str_starts_with($value, '-');
        $digits = ltrim($value, '+-0');
        $digits = $digits === '' ? '0' : $digits;
        $limit = $negative ? substr((string) PHP_INT_MIN, 1) : (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($limit)
            || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new SocketException("Redis integer [{$value}] exceeds the native integer range.");
        }

        return (int) $value;
    }

    /**
     * Read a bulk string.
     */
    private function readBulk(int $length): ?string
    {
        if ($length === -1) {
            return null;
        }

        if ($length < -1 || $length > PHP_INT_MAX - 2) {
            throw new SocketException("Invalid Redis bulk string length [{$length}].");
        }

        $payload = $this->readExact($length + 2);

        if (substr($payload, -2) !== Constants::CRLF) {
            throw new SocketException(
                'Redis bulk string is missing its trailing CRLF.'
            );
        }

        return substr($payload, 0, $length);
    }

    /**
     * Read an array.
     *
     * @return null|list<mixed>
     */
    private function readArray(int $length): ?array
    {
        if ($length === -1) {
            return null;
        }

        if ($length < -1) {
            throw new SocketException("Invalid Redis array length [{$length}].");
        }

        $values = [];

        for ($index = 0; $index < $length; ++$index) {
            $values[] = $this->receive();
        }

        return $values;
    }
}
