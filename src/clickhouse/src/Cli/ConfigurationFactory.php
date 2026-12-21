<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Cli;

use Hypervel\Database\DatabaseCliConfiguration;
use InvalidArgumentException;
use SensitiveParameter;

use function array_is_list;
use function array_merge;
use function filter_var;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function str_contains;
use function str_starts_with;

class ConfigurationFactory
{
    protected const string DEFAULT_COMMAND = 'clickhouse-client';

    protected const int DEFAULT_PORT = 9000;

    protected const int DEFAULT_SECURE_PORT = 9440;

    protected const array RESERVED_ARGUMENTS = [
        'host', 'port', 'database', 'user', 'password', 'ask-password',
        'ssh-key-file', 'ssh-key-passphrase', 'jwt', 'one-time-password',
        'login', 'oauth-url', 'oauth-client-id', 'oauth-audience',
        'secure', 'no-secure', 'config', 'config-file', 'connection',
    ];

    /**
     * Create native client configuration from the command's selected connection.
     *
     * @param array<string, mixed> $config
     */
    public function make(#[SensitiveParameter] array $config): DatabaseCliConfiguration
    {
        $cli = $config['cli'] ?? [];

        if (! is_array($cli)) {
            throw new InvalidArgumentException('ClickHouse cli must be an array.');
        }

        $secure = filter_var($cli['secure'] ?? $config['secure'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($secure === null) {
            throw new InvalidArgumentException('ClickHouse cli.secure must be a boolean.');
        }

        $port = $cli['port'] ?? ($secure ? self::DEFAULT_SECURE_PORT : self::DEFAULT_PORT);

        if ((! is_int($port) && ! is_string($port))
            || ($port = filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) === false) {
            throw new InvalidArgumentException('ClickHouse cli.port must be an integer between 1 and 65535.');
        }

        $configFile = $this->string(
            $cli['config_file'] ?? __DIR__ . '/../../resources/clickhouse-client.xml',
            'cli.config_file',
        );

        return new DatabaseCliConfiguration(
            $this->string($cli['command'] ?? self::DEFAULT_COMMAND, 'cli.command'),
            array_merge([
                // Explicit config disables ambient credential overrides; the first flag also bypasses native connection-string detection.
                '--config-file=' . $configFile,
                '--host=' . $this->string($cli['host'] ?? $config['host'] ?? null, 'host'),
                '--port=' . $port,
                '--database=' . $this->string($config['database'] ?? null, 'database'),
                $secure ? '--secure' : '--no-secure',
            ], $this->arguments($cli['arguments'] ?? [])),
            [
                'CLICKHOUSE_USER' => $this->string($config['username'] ?? null, 'username'),
                'CLICKHOUSE_PASSWORD' => $this->string($config['password'] ?? null, 'password', allowEmpty: true),
            ],
        );
    }

    /**
     * Validate long-form native options without reproducing the client's parser.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    protected function arguments(#[SensitiveParameter] array $arguments): array
    {
        if (! array_is_list($arguments)) {
            throw new InvalidArgumentException('ClickHouse cli.arguments must be a list of --name or --name=value options.');
        }

        foreach ($arguments as $argument) {
            if (! preg_match('/\A--([A-Za-z_][A-Za-z0-9_-]*)(?:=[^\x00]*)?\z/', $argument, $matches)) {
                throw new InvalidArgumentException('ClickHouse cli.arguments must use --name or --name=value without NUL bytes.');
            }

            foreach (self::RESERVED_ARGUMENTS as $reserved) {
                // Boost accepts abbreviations, so checking only the complete option name would allow overrides.
                if (str_starts_with($reserved, $matches[1])) {
                    throw new InvalidArgumentException('ClickHouse cli.arguments cannot override connection, authentication, or config-file options.');
                }
            }
        }

        return $arguments;
    }

    /**
     * Validate a process string without including its value in errors.
     */
    protected function string(#[SensitiveParameter] mixed $value, string $key, bool $allowEmpty = false): string
    {
        if (! is_string($value) || (! $allowEmpty && $value === '') || str_contains($value, "\0")) {
            throw new InvalidArgumentException("ClickHouse {$key} must be " . ($allowEmpty ? 'a' : 'a nonempty') . ' string without NUL bytes.');
        }

        return $value;
    }
}
