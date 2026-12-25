<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Handler\HeaderProcessor;
use GuzzleHttp\Handler\HostValidator;
use GuzzleHttp\Handler\Protocols;
use GuzzleHttp\Handler\ProxyEnv;
use GuzzleHttp\Handler\RequestFraming;
use GuzzleHttp\Handler\Timeout;
use GuzzleHttp\Handler\TlsVersion;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Rfc9110;
use GuzzleHttp\TransferStats;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Engine\Http\RawResponse;
use Hypervel\Support\FailureReporter;
use Hypervel\Support\Sleep;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionExtension;
use RuntimeException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_pop;
use function array_shift;
use function array_splice;
use function count;
use function defined;
use function explode;
use function hrtime;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_dir;
use function is_file;
use function is_readable;
use function is_string;
use function ob_end_clean;
use function ob_get_contents;
use function ob_start;
use function preg_match;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strtolower;
use function swoole_clear_error;
use function swoole_last_error;
use function trim;

/**
 * Send buffered, synchronous HTTP/1.1 requests in the current worker.
 *
 * @internal
 */
class SwooleHandler
{
    public const int MAX_IDLE_CONNECTIONS = 32;

    // Swoole retains the high-water allocation of its decoded response buffer.
    private const int MAX_IDLE_RESPONSE_SIZE = 1048576;

    private const array TLS_PROTOCOLS = [
        10 => SWOOLE_SSL_TLSv1,
        11 => SWOOLE_SSL_TLSv1_1,
        12 => SWOOLE_SSL_TLSv1_2,
        13 => SWOOLE_SSL_TLSv1_3,
    ];

    /** @var list<SwooleConnection> */
    private array $idleConnections = [];

    private bool $closed = false;

    private ?bool $zstd = null;

    /**
     * Set the number of idle connections retained across origins.
     */
    public function __construct(private readonly int $maxIdleConnections = self::MAX_IDLE_CONNECTIONS)
    {
    }

    /**
     * Settle the transfer before returning to the calling middleware.
     *
     * @param array<string, mixed> $options
     * @return PromiseInterface<ResponseInterface>
     */
    public function __invoke(RequestInterface $request, #[SensitiveParameter] array $options): PromiseInterface
    {
        try {
            $this->ensureOpen();

            if (! Coroutine::inCoroutine()) {
                throw new UnsupportedTransportException('requests outside a coroutine');
            }
            if (($options['synchronous'] ?? false) !== true) {
                throw new UnsupportedTransportException('async');
            }

            $this->validateOptions($options);
            $uri = $request->getUri();
            $scheme = $uri->getScheme();
            if (! in_array($scheme, Protocols::normalize($options['protocols'] ?? ['http', 'https']), true)) {
                throw new UnsupportedTransportException('protocols');
            }
            if ($uri->getHost() === '' || $uri->getUserInfo() !== '') {
                throw new UnsupportedTransportException('missing host or URI credentials');
            }
            HostValidator::assertRequestHost($request);
            if (ProxyEnv::resolveProxySelection($uri, $options['proxy'] ?? null)->hasProxy()) {
                throw new UnsupportedTransportException('proxy');
            }

            $host = trim(strtolower($uri->getHost()), '[]');
            $ssl = $scheme === 'https';
            $port = $uri->getPort() ?? ($ssl ? 443 : 80);
            // Swoole treats port zero as the scheme's default, which changes the destination.
            if ($port === 0) {
                throw new UnsupportedTransportException('port zero');
            }
            $tls = $this->tlsSettings($ssl, $host, $options);
            $timeout = Timeout::toMilliseconds($options['timeout'] ?? 0, 'timeout') / 1000;
            $connectTimeout = Timeout::toMilliseconds($options['connect_timeout'] ?? 60, 'connect_timeout') / 1000;
            $decode = ($options['decode_content'] ?? false) !== false;
            $framing = $this->prepareRequest($request);
            $contents = $request->getMethod() === 'HEAD' ? '' : $framing->materialize();

            if (($options['delay'] ?? 0) > 0) {
                swoole_clear_error();
                Sleep::usleep((int) ($options['delay'] * 1000));
                if (EngineCoroutine::isCanceled() && swoole_last_error() === SWOOLE_ERROR_CO_CANCELED) {
                    throw new CanceledException('The HTTP request was canceled.');
                }
            }

            $connection = $this->acquire($host, $port, $tls);

            return Create::promiseFor($this->transfer($connection, $framing->request, $contents, $decode, $timeout, $connectTimeout, $options));
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return Create::rejectionFor($exception);
        }
    }

    /**
     * Accept only options handled here or by the surrounding Guzzle stack.
     *
     * @param array<string, mixed> $options
     */
    private function validateOptions(#[SensitiveParameter] array $options): void
    {
        if (isset($options['on_stats']) && ! is_callable($options['on_stats'])) {
            throw new InvalidArgumentException('on_stats must be callable');
        }

        foreach ($options as $name => $value) {
            $supported = match ($name) {
                'allow_redirects', 'base_uri', 'body', 'cookies', 'expect', 'form_params', 'handler', 'headers',
                'http_errors', 'idn_conversion', 'json', 'map_request', 'query', 'request_factory', 'retries',
                'uri_factory', 'version', '__redirect_count', '__guzzle_digest_retries',
                PendingRequest::DATA_OPTION, PendingRequest::PRIOR_SENDS_OPTION,
                PendingRequest::TRACE_OPTION, PendingRequest::TRACE_PROPAGATION_OPTION,
                'sentry_enabled', 'telescope_enabled', 'telescope_tags',
                'cert', 'cert_type', 'connect_timeout', 'crypto_method', 'crypto_method_max', 'decode_content',
                'delay', 'on_stats', 'protocols', 'proxy', 'response_factory', 'ssl_key', 'ssl_key_type',
                'stream_factory', 'synchronous', 'timeout', 'verify' => true,
                'auth' => $value === null || $value === false || $value === [],
                'multiplex' => $value === null || $value === Multiplexing::NONE,
                'debug', 'stream' => $value === null || $value === false,
                'curl' => $value === null || $value === [],
                'crypto_groups', 'force_ip_resolve', 'multipart', 'on_headers', 'on_trailers', 'progress',
                'proxy_tls', 'read_timeout', 'sink', 'stream_context', PendingRequest::DESTINATION_POLICY_OPTION => $value === null,
                default => false,
            };

            if (! $supported) {
                throw new UnsupportedTransportException((string) $name);
            }
        }
    }

    /**
     * Check the prepared message before framing can remove unsupported fields.
     */
    private function prepareRequest(RequestInterface $request): RequestFraming
    {
        if ($request->getProtocolVersion() !== '1.1') {
            throw new UnsupportedTransportException('version');
        }
        if (strcasecmp($request->getMethod(), 'CONNECT') === 0) {
            throw new UnsupportedTransportException('CONNECT');
        }

        foreach ($request->getHeaders() as $name => $values) {
            if (! is_string($name)) {
                throw new UnsupportedTransportException('numeric header names');
            }
            $field = strtolower($name);
            if (count($values) !== 1 && $field !== 'cookie') {
                throw new UnsupportedTransportException("repeated {$name} headers");
            }
            if ($field === 'transfer-encoding' || $field === 'upgrade' || $field === 'proxy-authorization'
                || ($field === 'expect' && $values[0] !== '')
                || ($field === 'accept-encoding' && ! defined('SWOOLE_HAVE_COMPRESSION'))) {
                throw new UnsupportedTransportException($name);
            }
        }

        $sendBody = $request->getMethod() !== 'HEAD';
        $framing = RequestFraming::analyze($request, $sendBody);
        if (! $sendBody) {
            if ($framing->contentLength > 0) {
                throw new UnsupportedTransportException('nonzero HEAD Content-Length');
            }

            return $framing;
        }

        if (str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'multipart/')) {
            throw new UnsupportedTransportException('multipart');
        }
        $body = $request->getBody();
        $uri = $body->getMetadata('uri');
        if ($framing->bodySize === null || ! $body->isSeekable()
            || ($uri !== 'php://temp' && $uri !== 'php://memory' && ! str_starts_with((string) $uri, 'php://temp/maxmemory:'))) {
            throw new UnsupportedTransportException('file or streaming request body');
        }

        return $framing;
    }

    /**
     * Resolve the TLS settings that identify a reusable connection.
     *
     * @param array<string, mixed> $options
     * @return array<string, bool|int|string>
     */
    private function tlsSettings(bool $ssl, string $host, #[SensitiveParameter] array $options): array
    {
        $minimum = $options['crypto_method'] ?? ($ssl ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT : null);
        $maximum = $options['crypto_method_max'] ?? null;
        TlsVersion::assertRange($minimum, $maximum);
        $first = $minimum === null ? 10 : TlsVersion::ordinal('crypto_method', $minimum);
        $last = $maximum === null ? 13 : TlsVersion::ordinal('crypto_method_max', $maximum);

        $verify = $options['verify'] ?? true;
        if (! is_bool($verify)) {
            $this->validateTlsFile('verify', $verify);
        }
        foreach (['cert', 'ssl_key'] as $name) {
            $type = $options[$name . '_type'] ?? null;
            if ($type !== null) {
                if (! is_string($type)) {
                    throw new InvalidArgumentException("{$name}_type must be a string.");
                }
                if (strcasecmp($type, 'PEM') !== 0) {
                    throw new UnsupportedTransportException($name . '_type');
                }
            }
            if (isset($options[$name])) {
                if (is_array($options[$name])) {
                    throw new UnsupportedTransportException($name);
                }
                $this->validateTlsFile($name, $options[$name]);
            }
        }
        if (isset($options['cert']) !== isset($options['ssl_key'])) {
            throw new UnsupportedTransportException('cert without ssl_key or ssl_key without cert');
        }
        if (! $ssl) {
            return [];
        }

        $protocols = 0;
        for ($version = $first; $version <= $last; ++$version) {
            $protocols |= self::TLS_PROTOCOLS[$version];
        }
        $settings = [
            'ssl_protocols' => $protocols,
            'ssl_host_name' => $host,
            'ssl_verify_peer' => $verify !== false,
            'ssl_verify_host' => $verify !== false,
        ];
        if (is_string($verify)) {
            $settings['ssl_cafile'] = $verify;
        }
        if (isset($options['cert'])) {
            $settings['ssl_cert_file'] = $options['cert'];
            $settings['ssl_key_file'] = $options['ssl_key'];
        }

        return $settings;
    }

    /**
     * Distinguish cURL's CA directory support from an invalid TLS file.
     */
    private function validateTlsFile(string $name, mixed $path): void
    {
        if (is_string($path) && is_file($path) && is_readable($path)) {
            return;
        }

        if ($name === 'verify' && is_string($path) && is_dir($path)) {
            throw new UnsupportedTransportException($name);
        }

        throw new InvalidArgumentException("The [{$name}] option must point to a readable file.");
    }

    /**
     * Reject requests using a retired handler.
     */
    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new LogicException('This Swoole HTTP handler has been closed.');
        }
    }

    /**
     * Borrow the newest matching connection before any I/O can yield.
     *
     * @param array<string, bool|int|string> $tls
     */
    private function acquire(string $host, int $port, #[SensitiveParameter] array $tls): SwooleConnection
    {
        // Preparation or a request delay may have yielded since dispatch.
        $this->ensureOpen();

        $last = count($this->idleConnections) - 1;
        for ($index = $last; $index >= 0; --$index) {
            $connection = $this->idleConnections[$index];
            if ($connection->host === $host && $connection->port === $port && $connection->tls === $tls) {
                if ($index === $last) {
                    array_pop($this->idleConnections);
                } else {
                    array_splice($this->idleConnections, $index, 1);
                }

                return $connection;
            }
        }

        return new SwooleConnection($host, $port, $tls);
    }

    /**
     * Release the socket before calling any user-provided factory or stats callback.
     *
     * @param array<string, mixed> $options
     */
    private function transfer(SwooleConnection $connection, RequestInterface $request, string $contents, bool $decode, float $timeout, float $connectTimeout, #[SensitiveParameter] array $options): ResponseInterface
    {
        $started = hrtime(true) / 1e9;
        $response = $failure = null;
        try {
            $raw = $connection->send($request, $contents, $decode, $started, $timeout, $connectTimeout);
            $this->prepareResponse($request, $raw, $decode);
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        $stats = $connection->stats;
        $elapsed = hrtime(true) / 1e9 - $started;
        if ($failure !== null || $this->closed || $this->maxIdleConnections === 0
            || ! $connection->client->isConnected() || strlen($raw->body) > self::MAX_IDLE_RESPONSE_SIZE) {
            $connection->client->close();
        } else {
            if (count($this->idleConnections) === $this->maxIdleConnections) {
                array_shift($this->idleConnections)->client->close();
            }
            $this->idleConnections[] = $connection;
        }

        if ($failure === null) {
            try {
                $response = $this->createResponse($raw, $options);
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        }
        if (isset($options['on_stats'])) {
            $stats['transport'] = HttpTransport::Swoole->value;
            $stats['total_time'] = $elapsed;
            try {
                $options['on_stats'](new TransferStats($request, $response, $elapsed, $failure, $stats));
            } catch (Throwable $exception) {
                throw FailureReporter::preferCancellation($failure, $exception);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $response;
    }

    /**
     * Reject malformed native responses before the connection can be reused.
     */
    private function prepareResponse(RequestInterface $request, RawResponse $response, bool $decode): void
    {
        if ($response->statusCode < 100 || $response->statusCode >= 600) {
            throw new NetworkException('Invalid HTTP response status.', $request);
        }

        $headers = $response->headers;
        foreach ($headers as $name => $values) {
            if (! Rfc9110::isToken((string) $name)) {
                throw new NetworkException('Invalid HTTP response header name.', $request);
            }
            foreach ($values as $value) {
                if (! Rfc9110::isFieldValue($value)) {
                    throw new NetworkException('Invalid HTTP response header value.', $request);
                }
            }
        }

        try {
            $length = HeaderProcessor::validateResponseFraming($request->getMethod(), $response->statusCode, $headers);
            HeaderProcessor::assertContentLengthWithinPlatformLimit($length);
        } catch (RuntimeException $exception) {
            throw new NetworkException($exception->getMessage(), $request, $exception);
        }

        if (! $decode || ! isset($headers['content-encoding']) || ! HeaderProcessor::responseCanHaveBody($request->getMethod(), $response->statusCode)) {
            return;
        }

        // Swoole passes an unknown single coding through unchanged.
        $coding = null;
        foreach ($headers['content-encoding'] as $field) {
            foreach (explode(',', $field) as $token) {
                $token = trim($token, " \t");
                if ($token === '') {
                    continue;
                }
                if ($coding !== null) {
                    throw new NetworkException('Layered HTTP content encodings are unsupported.', $request);
                }
                $coding = strtolower($token);
            }
        }
        if ($coding === null || $coding === 'identity') {
            return;
        }

        $supported = match ($coding) {
            'gzip', 'deflate' => defined('SWOOLE_HAVE_ZLIB') && SWOOLE_HAVE_ZLIB,
            'br' => defined('SWOOLE_HAVE_BROTLI') && SWOOLE_HAVE_BROTLI,
            'zstd' => $this->zstd ??= $this->supportsZstd(),
            default => false,
        };
        if (! $supported) {
            throw new NetworkException('Unsupported HTTP content encoding.', $request);
        }

        $response->headers['x-encoded-content-encoding'] = $headers['content-encoding'];
        unset($response->headers['content-encoding']);
        if (isset($headers['content-length'])) {
            $response->headers['x-encoded-content-length'] = $headers['content-length'];
            unset($response->headers['content-length']);
        }
    }

    /**
     * Check Swoole's build because 6.3.2 omits the zstd capability constant.
     */
    private function supportsZstd(): bool
    {
        if (defined('SWOOLE_HAVE_ZSTD')) {
            return SWOOLE_HAVE_ZSTD;
        }

        ob_start();
        try {
            (new ReflectionExtension('swoole'))->info();

            return preg_match('/^zstd\s*=>\s*(?:enabled|\d)/mi', ob_get_contents()) === 1;
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Populate a PSR response using the configured message factories.
     *
     * @param array<string, mixed> $options
     */
    private function createResponse(RawResponse $raw, #[SensitiveParameter] array $options): ResponseInterface
    {
        $body = ($options['stream_factory'] ?? new HttpFactory)->createStream($raw->body);
        $factory = $options['response_factory'] ?? null;
        if ($factory === null || $factory instanceof HttpFactory) {
            return new PsrResponse($raw->statusCode, $raw->headers, $body, $raw->version);
        }

        $response = $factory->createResponse($raw->statusCode)->withProtocolVersion($raw->version);
        foreach ($raw->headers as $name => $values) {
            $response = $response->withAddedHeader((string) $name, $values);
        }

        return $response->withBody($body);
    }

    /**
     * Retire this handler and close idle sockets. Active calls close on return.
     */
    public function close(): void
    {
        $this->closed = true;
        $connections = $this->idleConnections;
        $this->idleConnections = [];

        foreach ($connections as $connection) {
            $connection->client->close();
        }
    }
}
