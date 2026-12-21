<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use InvalidArgumentException;
use SensitiveParameter;

use function explode;
use function filter_var;
use function is_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function substr;

readonly class Endpoint
{
    protected const int DEFAULT_PORT = 8123;

    protected const int DEFAULT_SECURE_PORT = 8443;

    protected const float DEFAULT_CONNECT_TIMEOUT = 5.0;

    public string $host;

    public int $port;

    public string $database;

    public string $username;

    public string $password;

    public bool $secure;

    /**
     * @var array{verify_peer: bool, verify_host: bool, ca_file: ?string, certificate: ?string, private_key: ?string, passphrase: ?string}
     */
    public array $tls;

    public string $timezone;

    public float $connectTimeout;

    public ?float $timeout;

    /**
     * @var array<string, bool|float|int|string>
     */
    public array $settings;

    /**
     * Create a validated endpoint from a URL-parsed, single-host configuration.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(#[SensitiveParameter] array $config)
    {
        if (($config['driver'] ?? null) !== 'clickhouse') {
            throw new InvalidArgumentException('ClickHouse endpoints require the clickhouse driver and URL scheme.');
        }

        $this->host = $this->normalizeHost($config['host'] ?? null);
        $this->secure = $this->boolean($config['secure'] ?? false, 'secure');
        $port = $config['port'] ?? ($this->secure ? self::DEFAULT_SECURE_PORT : self::DEFAULT_PORT);

        if ((! is_int($port) && ! is_string($port))
            || ($port = filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) === false) {
            throw new InvalidArgumentException('ClickHouse port must be an integer between 1 and 65535.');
        }

        $this->port = $port;
        $this->database = $this->string($config['database'] ?? null, 'database');
        $this->username = $this->string($config['username'] ?? null, 'username');
        $this->password = $this->string($config['password'] ?? null, 'password', allowEmpty: true);
        $this->timezone = $this->string($config['timezone'] ?? 'UTC', 'timezone');
        $this->connectTimeout = $this->positiveNumber($config['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT, 'connect_timeout');
        $this->timeout = isset($config['timeout']) ? $this->positiveNumber($config['timeout'], 'timeout') : null;
        $this->tls = $this->normalizeTls($config['tls'] ?? []);

        $settings = $config['settings'] ?? [];

        if (! is_array($settings)) {
            throw new InvalidArgumentException('ClickHouse settings must be an array of named scalar values.');
        }

        Transport::validateSettings($settings);

        $this->settings = $settings;
    }

    /**
     * Get the HTTP address without credentials or query parameters.
     */
    public function url(): string
    {
        $host = str_contains($this->host, ':') ? '[' . str_replace('%', '%25', $this->host) . ']' : $this->host;

        return ($this->secure ? 'https' : 'http') . '://' . $host . ':' . $this->port . '/';
    }

    /**
     * Normalize an IPv6 literal or a hostname without URL components.
     */
    protected function normalizeHost(mixed $host): string
    {
        $host = $this->string($host, 'host');

        if (str_contains($host, ':')) {
            if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
                $host = substr($host, 1, -1);
            }

            $parts = explode('%', $host, 2);

            if (filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
                || (isset($parts[1]) && ! preg_match('/\A[A-Za-z0-9_.-]+\z/', $parts[1]))) {
                throw new InvalidArgumentException('ClickHouse host must be a hostname or an IP address, without a scheme, port, or path.');
            }
        } elseif (preg_match('/[\x00-\x20\x7f\/\\\@?#\[\]%]/', $host)) {
            throw new InvalidArgumentException('ClickHouse host must be a hostname or an IP address, without a scheme, port, or path.');
        }

        return $host;
    }

    /**
     * Normalize TLS options without opening certificate files.
     *
     * @return array{verify_peer: bool, verify_host: bool, ca_file: ?string, certificate: ?string, private_key: ?string, passphrase: ?string}
     */
    protected function normalizeTls(#[SensitiveParameter] mixed $config): array
    {
        if (! is_array($config)) {
            throw new InvalidArgumentException('ClickHouse tls must be an array.');
        }

        $tls = [
            'verify_peer' => $this->boolean($config['verify_peer'] ?? true, 'tls.verify_peer'),
            'verify_host' => $this->boolean($config['verify_host'] ?? true, 'tls.verify_host'),
        ];

        foreach (['ca_file', 'certificate', 'private_key', 'passphrase'] as $key) {
            $tls[$key] = isset($config[$key]) ? $this->string($config[$key], 'tls.' . $key) : null;
        }

        if (($tls['certificate'] === null) !== ($tls['private_key'] === null)) {
            throw new InvalidArgumentException('ClickHouse tls.certificate and tls.private_key must be supplied together.');
        }

        if ($tls['passphrase'] !== null && $tls['certificate'] === null) {
            throw new InvalidArgumentException('ClickHouse tls.passphrase requires tls.certificate and tls.private_key.');
        }

        return $tls;
    }

    /**
     * Validate a configuration string without including its value in errors.
     */
    protected function string(#[SensitiveParameter] mixed $value, string $key, bool $allowEmpty = false): string
    {
        if (! is_string($value) || (! $allowEmpty && $value === '') || str_contains($value, "\0")) {
            throw new InvalidArgumentException("ClickHouse {$key} must be " . ($allowEmpty ? 'a' : 'a nonempty') . ' string without NUL bytes.');
        }

        return $value;
    }

    /**
     * Normalize a boolean from configuration or URL query options.
     */
    protected function boolean(mixed $value, string $key): bool
    {
        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($boolean === null) {
            throw new InvalidArgumentException("ClickHouse {$key} must be a boolean.");
        }

        return $boolean;
    }

    /**
     * Normalize a finite, positive timeout in seconds.
     */
    protected function positiveNumber(mixed $value, string $key): float
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || ! is_numeric($value) || ! is_finite((float) $value) || (float) $value <= 0) {
            throw new InvalidArgumentException("ClickHouse {$key} must be a finite number greater than zero.");
        }

        return (float) $value;
    }
}
