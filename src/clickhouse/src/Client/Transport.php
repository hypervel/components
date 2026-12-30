<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Closure;
use CurlHandle;
use Hypervel\ClickHouse\Exceptions\ClickHouseException;
use Hypervel\ClickHouse\Exceptions\ConnectionException;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\StreamClosedException;
use Hypervel\Engine\Coroutine;
use Hypervel\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_replace;
use function ceil;
use function curl_errno;
use function curl_exec;
use function curl_getinfo;
use function curl_init;
use function curl_reset;
use function curl_setopt_array;
use function curl_strerror;
use function curl_version;
use function defined;
use function hrtime;
use function http_build_query;
use function is_scalar;
use function is_string;
use function max;
use function min;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;
use function version_compare;

class Transport implements Transient
{
    // PHP 8.4 does not expose libcurl's read-abort constant.
    protected const int CURL_READFUNC_ABORT = 0x10000000;

    protected const int ERROR_TAIL_BYTES = 8192;

    protected const array STANDARD_SETTINGS = [
        'http_write_exception_in_output_format' => 1,
        'output_format_json_quote_64bit_integers' => 1,
        'output_format_json_quote_decimals' => 1,
        'output_format_json_quote_64bit_floats' => 0,
        'output_format_json_quote_denormals' => 1,
        'output_format_json_named_tuples_as_objects' => 1,
        'output_format_json_map_as_array_of_tuples' => 1,
    ];

    protected const array RESERVED_SETTINGS = [
        'query' => 'Pass SQL to a connection query method.',
        'user' => 'Use the connection credentials.',
        'password' => 'Use the connection credentials.',
        'query_id' => 'Use QueryOptions::queryId().',
        'session_id' => 'Use Connection::session().',
        'session_timeout' => 'Use Connection::session().',
        'session_check' => 'Use Connection::session().',
        'close_session' => 'Use Connection::session().',
        'compress' => 'Compression is managed by the transport.',
        'decompress' => 'Compression is managed by the transport.',
        'client_protocol_version' => 'The protocol is managed by the transport.',
    ];

    protected ?CurlHandle $handle = null;

    protected int $activeRequests = 0;

    protected bool $closed = false;

    protected string $serverVersion;

    /**
     * Create a transport without opening its physical endpoint.
     */
    public function __construct(protected readonly Endpoint $endpoint)
    {
    }

    /**
     * Get the selected endpoint for operation diagnostics and control requests.
     */
    public function getEndpoint(): Endpoint
    {
        return $this->endpoint;
    }

    /**
     * Validate an endpoint before application SQL uses its retained handle.
     */
    public function open(float $connectionDeadline): void
    {
        if (isset($this->serverVersion)) {
            return;
        }

        $sql = 'SELECT version() FORMAT TabSeparatedRaw';
        $request = new Request($sql, $sql);
        $response = new Response((string) Str::uuid7());
        $version = '';
        $timeout = min(
            $this->endpoint->timeout ?? INF,
            $connectionDeadline - hrtime(true) / 1_000_000_000,
        );

        try {
            // Baseline detection cannot use settings that require the minimum server version.
            $this->send(
                $request,
                $response,
                UploadReader::fromChunks([$sql]),
                ['http_write_exception_in_output_format' => 0],
                static function (string $chunk) use (&$version): bool {
                    $version .= $chunk;

                    return true;
                },
                'text/plain',
                $timeout,
                $connectionDeadline,
                ['X-ClickHouse-Format: TabSeparatedRaw'],
            );
            $version = trim($version);

            if (! preg_match('/\A\d+\.\d+\.\d+\.\d+\z/', $version)) {
                throw new ConnectionException('The ClickHouse endpoint returned a malformed version response.', $this->endpoint->url(), $response->queryId, request: $request);
            }

            if (version_compare($version, '26.11', '<')) {
                throw new InvalidArgumentException("ClickHouse endpoint [{$this->endpoint->url()}] runs version [{$version}]; version 26.11 or later is required.");
            }

            $this->serverVersion = $version;
        } finally {
            if (! isset($this->serverVersion)) {
                $this->handle = null;
            }
        }
    }

    /**
     * Get the version validated when the transport was opened.
     */
    public function getServerVersion(): string
    {
        return $this->serverVersion;
    }

    /**
     * Check an already-open endpoint without query or session state.
     */
    public function ping(): bool
    {
        if ($this->closed) {
            return false;
        }

        if (! isset($this->serverVersion) && $this->handle === null && ! $this->isBusy()) {
            return true;
        }

        // A direct health check waits on the server in the caller; pool maintenance runs it without sessions.
        ConnectionResolver::releaseIdleConnections();

        try {
            [$handle, $primary] = $this->checkoutHandle();
            $healthy = false;

            try {
                $options = $this->curlOptions($this->endpoint->connectTimeout, $this->endpoint->timeout);
                $options[CURLOPT_URL] = $this->endpoint->url() . 'ping';
                $options[CURLOPT_HTTPGET] = true;
                $options[CURLOPT_WRITEFUNCTION] = static fn (CurlHandle $handle, string $chunk): int => strlen($chunk);
                curl_setopt_array($handle, $options);
                $result = curl_exec($handle);

                if ($result === false && curl_errno($handle) === CURLE_ABORTED_BY_CALLBACK && Coroutine::isCanceled()) {
                    throw new CanceledException('The ClickHouse health check was canceled.');
                }

                return $healthy = $result === true && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
            } finally {
                $this->releaseHandle($handle, $primary, $healthy);
            }
        } catch (Throwable $exception) {
            if (FrameworkCoroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * Close the idle handle and prevent active requests from returning theirs to it.
     */
    public function close(): void
    {
        $this->closed = true;
        $this->handle = null;
    }

    /**
     * Determine whether any iteration still owns a physical request.
     */
    public function isBusy(): bool
    {
        return $this->activeRequests > 0;
    }

    /**
     * Validate generic settings when their immutable endpoint or query value is created.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public static function validateSettings(array $settings): void
    {
        foreach ($settings as $name => $value) {
            if (! is_string($name) || ! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name) || ! is_scalar($value)) {
                throw new InvalidArgumentException('ClickHouse settings must be an array of named scalar values.');
            }

            // @TODO Remove this restriction once the supported baseline fixes https://github.com/ClickHouse/ClickHouse/issues/118396.
            if ($name === 'profile') {
                throw new InvalidArgumentException('Per-request profiles can override protected settings. Assign the profile to the database user or pass settings explicitly.');
            }

            if (isset(self::RESERVED_SETTINGS[$name])) {
                throw new InvalidArgumentException("The ClickHouse setting [{$name}] is managed by the transport. " . self::RESERVED_SETTINGS[$name]);
            }

            if (str_starts_with($name, 'param_')) {
                throw new InvalidArgumentException('ClickHouse parameter settings must be supplied through query bindings.');
            }
        }
    }

    /**
     * Merge validated settings while preserving the operation's wire and completion contracts.
     *
     * @param array<string, bool|float|int|string> $settings
     * @param array<string, bool|float|int|string> $operationDefaults
     * @param array<string, bool|float|int|string> $protectedSettings
     * @return array<string, bool|float|int|string>
     */
    public function prepareSettings(
        array $settings = [],
        array $operationDefaults = [],
        array $protectedSettings = [],
        string $inputFormat = '',
        ?string $outputFormat = null,
    ): array {
        $settings = array_replace($this->endpoint->settings, $operationDefaults, $settings);

        return array_replace(
            $settings,
            $outputFormat === null ? self::STANDARD_SETTINGS : ['http_write_exception_in_output_format' => 0],
            ['stream_like_engine_allow_direct_select' => 0],
            $protectedSettings,
            [
                'database' => $this->endpoint->database,
                'session_timezone' => $this->endpoint->timezone,
                'enable_http_compression' => 1,
                'compression' => 'none',
                'run_query_in_background' => 0,
                'format' => '',
                'input_format' => $inputFormat,
                'output_format' => $outputFormat ?? 'JSONCompactEachRowWithProgress',
            ],
        );
    }

    /**
     * Prefer a received server failure over a simultaneous transport or parser failure.
     */
    public function throwIfFailed(Request $request, Response $response, ?Throwable $failure = null): void
    {
        if (($failure !== null && FrameworkCoroutine::causedByCancellation($failure)) || $failure instanceof StreamClosedException || $failure instanceof ClickHouseException) {
            throw $failure;
        }

        if ($response->exception !== null || ($response->status !== 0 && ($response->status < 200 || $response->status >= 300)) || $response->exceptionCode > 0) {
            $message = $response->exception === null
                ? 'ClickHouse request failed with HTTP status [' . $response->status . '].'
                : substr($response->exception, 0, self::ERROR_TAIL_BYTES);
            $code = $response->exceptionCode ?? 0;

            if ($code === 0 && preg_match('/\ACode:\s*(\d+)\./', $message, $matches)) {
                $code = (int) $matches[1];
            }

            if ($code === 516) {
                $message = 'ClickHouse authentication failed.';
            } elseif (str_contains($message, 'HTML Form Exception: Field value too long')) {
                $message .= ' Use an external table or an insert body for larger values.';
            }

            throw new ClickHouseException($message, $this->endpoint->url(), $response->queryId, $code, $failure, $request);
        }

        // Reclassifying a code-zero protocol failure as its induced curl abort
        // would authorize retry and discard the original failure's identity.
        if ($failure instanceof ConnectionException) {
            throw $failure;
        }

        if ($response->curlError !== 0) {
            // curl_error() can include the request URL and its settings. The native
            // error-code description carries the failure without those values.
            throw new ConnectionException(
                'ClickHouse transfer failed: ' . curl_strerror($response->curlError) . '.',
                $this->endpoint->url(),
                $response->queryId,
                $response->curlError,
                $failure,
                $request,
            );
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * Execute curl with iteration-owned callbacks and release every upload reference.
     *
     * @param array<string, bool|float|int|string> $settings
     * @param Closure(string): bool $push
     * @param list<string> $headers
     */
    public function send(
        Request $request,
        Response $response,
        UploadReader $upload,
        array $settings,
        Closure $push,
        string $contentType,
        ?float $timeout,
        ?float $connectionDeadline,
        array $headers = [],
    ): void {
        if ($this->closed) {
            throw new LogicException('The ClickHouse transport is closed.');
        }

        if ($response->queryId === '') {
            throw new InvalidArgumentException('A ClickHouse query ID must not be empty.');
        }

        $endpoint = $response->endpoint = $this->endpoint->url();

        try {
            // Control requests and handshakes run in the caller, which must not hold
            // idle sessions while the server responds; a response producer has none.
            ConnectionResolver::releaseIdleConnections();
            [$handle, $primary] = $this->checkoutHandle($request, $response->queryId);
        } catch (Throwable $exception) {
            $upload->close();

            throw $exception;
        }

        $result = null;
        $tail = '';
        $errorPrefix = '';
        $raw = ! $settings['http_write_exception_in_output_format'];
        $callbackFailure = null;

        try {
            $connectTimeout = $this->endpoint->connectTimeout;

            if ($connectionDeadline !== null) {
                $connectTimeout = min($connectTimeout, $connectionDeadline - hrtime(true) / 1_000_000_000);

                if ($connectTimeout <= 0) {
                    throw new ConnectionException('The ClickHouse connection deadline expired.', $this->endpoint->url(), $response->queryId, CURLE_OPERATION_TIMEDOUT, request: $request);
                }
            }

            $options = $this->curlOptions($connectTimeout, $timeout ?? $this->endpoint->timeout);
            $options[CURLOPT_URL] = $endpoint . '?' . http_build_query(['query_id' => $response->queryId] + $settings, arg_separator: '&', encoding_type: PHP_QUERY_RFC3986);
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: ' . $contentType, 'Expect:', ...$headers];

            if ($upload->compressed) {
                $options[CURLOPT_HTTPHEADER][] = 'Content-Encoding: gzip';
            }

            if (self::needsRewindGuard()) {
                $attempts = 0;
                $options[CURLOPT_PREREQFUNCTION] = static function () use (&$attempts): int {
                    return ++$attempts === 1 ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
                };
            }

            // Throwing through PHP's curl callbacks can look like EOF or consumed
            // output. Abort natively, then rethrow after curl returns to PHP.
            $options[CURLOPT_READFUNCTION] = static function (CurlHandle $handle, mixed $stream, int $length) use ($upload, &$callbackFailure): string|int {
                try {
                    // @phpstan-ignore argument.type (curl requests a positive byte count)
                    return $upload->read($length);
                } catch (Throwable $exception) {
                    $callbackFailure = FrameworkCoroutine::preferCancellation($callbackFailure, $exception);

                    return self::CURL_READFUNC_ABORT;
                }
            };
            $options[CURLOPT_WRITEFUNCTION] = static function (CurlHandle $handle, string $chunk) use ($push, $response, $raw, &$tail, &$errorPrefix, &$callbackFailure): int {
                try {
                    if ($raw) {
                        $tail = substr($tail . $chunk, -self::ERROR_TAIL_BYTES);
                    }

                    if ($response->status >= 400 && strlen($errorPrefix) < self::ERROR_TAIL_BYTES) {
                        $errorPrefix .= substr($chunk, 0, self::ERROR_TAIL_BYTES - strlen($errorPrefix));
                    }

                    return $push($chunk) ? strlen($chunk) : 0;
                } catch (Throwable $exception) {
                    $callbackFailure = FrameworkCoroutine::preferCancellation($callbackFailure, $exception);

                    return 0;
                }
            };
            $options[CURLOPT_HEADERFUNCTION] = static function (CurlHandle $handle, string $line) use ($request, $response, $endpoint, &$callbackFailure): int {
                try {
                    if (preg_match('/\AHTTP\/\S+\s+(\d{3})(?:\s|$)/', $line, $matches)) {
                        $response->status = (int) $matches[1];
                    } elseif (($separator = strpos($line, ':')) !== false) {
                        $response->recordHeader(substr($line, 0, $separator), trim(substr($line, $separator + 1)));
                    }

                    return strlen($line);
                } catch (Throwable $exception) {
                    $callbackFailure ??= $exception instanceof JsonException
                        ? new ConnectionException('The ClickHouse response contains an invalid summary header.', $endpoint, $response->queryId, previous: $exception, request: $request)
                        : $exception;

                    return 0;
                }
            };

            curl_setopt_array($handle, $options);
            $result = curl_exec($handle);
            $response->curlError = $result === false ? curl_errno($handle) : 0;
            $response->transferCompleted = $result === true;

            if ($callbackFailure !== null) {
                throw $callbackFailure;
            }

            if ($response->curlError === CURLE_ABORTED_BY_CALLBACK && Coroutine::isCanceled()) {
                throw new CanceledException('The ClickHouse request was canceled.');
            }
        } finally {
            // Packet decoding can cancel the producer before curl returns normally.
            $this->readFailure($response, $errorPrefix, $tail);
            $response->sent = curl_getinfo($handle, CURLINFO_REQUEST_SIZE) > 0;
            $reusable = false;

            try {
                $upload->close();
                $reusable = $result === true;
            } finally {
                $this->releaseHandle($handle, $primary, $reusable);
            }
        }

        $this->throwIfFailed($request, $response);
    }

    // @TODO Remove when libcurl >= 8.14 is required. On a lost reply, 8.7–8.13
    // ignore a failed rewind and resend the POST with an empty body (curl/curl#17150).
    private static function needsRewindGuard(): bool
    {
        static $version = curl_version()['version_number'] ?? 0;
        static $required = defined('CURLOPT_PREREQFUNCTION') && $version >= 0x080700 && $version < 0x080E00;

        return $required;
    }

    /**
     * Check out the idle handle, or own a temporary one during a nested request.
     *
     * @return array{CurlHandle, bool}
     */
    protected function checkoutHandle(?Request $request = null, ?string $queryId = null): array
    {
        $primary = $this->handle !== null || $this->activeRequests === 0;
        $handle = $this->handle ?? curl_init();
        $this->handle = null;

        if ($handle === false) {
            throw new ConnectionException('Could not initialize ClickHouse curl transport.', $this->endpoint->url(), $queryId, request: $request);
        }

        ++$this->activeRequests;

        return [$handle, $primary];
    }

    /**
     * Detach request callbacks and retain only a clean primary handle.
     */
    protected function releaseHandle(CurlHandle $handle, bool $primary, bool $reusable): void
    {
        --$this->activeRequests;

        if ($primary && $reusable && ! $this->closed) {
            // @TODO Remove when curl_reset() releases callbacks on all supported PHP and Swoole builds (php/php-src#25000).
            static $callbacks = [
                CURLOPT_HEADERFUNCTION => null,
                CURLOPT_READFUNCTION => null,
                CURLOPT_WRITEFUNCTION => null,
            ] + (self::needsRewindGuard() ? [CURLOPT_PREREQFUNCTION => null] : []);
            curl_setopt_array($handle, $callbacks);
            curl_reset($handle);
            $this->handle = $handle;
        }
    }

    /**
     * Configure authentication, TLS, and timeouts without query state.
     *
     * @return array<int, mixed>
     */
    protected function curlOptions(float $connectTimeout, ?float $timeout): array
    {
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TCP_KEEPALIVE => 1,
            CURLOPT_USERNAME => $this->endpoint->username,
            CURLOPT_PASSWORD => $this->endpoint->password,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_ACCEPT_ENCODING => '',
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) ceil($connectTimeout * 1000)),
            CURLOPT_TIMEOUT_MS => $timeout === null ? 0 : max(1, (int) ceil($timeout * 1000)),
            CURLOPT_SSL_VERIFYPEER => $this->endpoint->tls['verify_peer'],
            CURLOPT_SSL_VERIFYHOST => $this->endpoint->tls['verify_host'] ? 2 : 0,
        ];

        foreach ([
            'ca_file' => CURLOPT_CAINFO,
            'certificate' => CURLOPT_SSLCERT,
            'private_key' => CURLOPT_SSLKEY,
            'passphrase' => CURLOPT_KEYPASSWD,
        ] as $key => $option) {
            if ($this->endpoint->tls[$key] !== null) {
                $options[$option] = $this->endpoint->tls[$key];
            }
        }

        return $options;
    }

    /**
     * Recognize bounded native errors without including response rows in diagnostics.
     */
    protected function readFailure(Response $response, string $errorPrefix, string $tail): void
    {
        // Per-response tags must not fill the worker's PCRE cache with single-use patterns.
        if ($response->exceptionTag !== null
            && preg_match('~(?:\A|\n)([0-9]+) ([^\r\n]+)\r\n__exception__\r\n\z~', $tail, $matches, PREG_OFFSET_CAPTURE)
            && $matches[2][0] === $response->exceptionTag) {
            $end = $matches[1][1];
            $length = min((int) $matches[1][0], $end);
            $response->exception = substr($tail, $end - $length, $length);
        } elseif (str_starts_with($errorPrefix, 'Code:') || str_contains($errorPrefix, 'HTML Form Exception: Field value too long')) {
            $response->exception = $errorPrefix;
        }
    }
}
