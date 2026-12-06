<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

use InvalidArgumentException;

use function filter_var;
use function preg_match;
use function str_contains;
use function str_starts_with;

final class EndpointParser
{
    /**
     * Parse a host and port endpoint.
     *
     * @return array{0: string, 1: int}
     */
    public static function parse(
        string $endpoint,
        ?int $defaultPort = null,
        bool $allowEphemeralPort = false,
    ): array {
        if (str_starts_with($endpoint, '[')) {
            if (preg_match('/^\[([^]]+)]:(\d+)\z/', $endpoint, $matches) !== 1
                || filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new InvalidArgumentException('SSH endpoints must use host:port or [IPv6]:port format.');
            }

            $host = $matches[1];
            $port = (int) $matches[2];
        } elseif (preg_match('/^([^:]+):(\d+)\z/', $endpoint, $matches) === 1) {
            $host = $matches[1];
            $port = (int) $matches[2];
        } elseif ($defaultPort !== null && ! str_contains($endpoint, ':')) {
            $host = $endpoint;
            $port = $defaultPort;
        } else {
            throw new InvalidArgumentException('SSH endpoints must use host:port or [IPv6]:port format.');
        }

        return [
            self::validateHost($host),
            $allowEphemeralPort && $port === 0 ? 0 : self::validatePort($port),
        ];
    }

    /**
     * Format a canonical host and port endpoint.
     */
    public static function format(string $host, int $port, bool $allowEphemeralPort = false): string
    {
        $host = self::validateHost($host);
        $port = $allowEphemeralPort && $port === 0 ? 0 : self::validatePort($port);

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
            ? "{$host}:{$port}"
            : "[{$host}]:{$port}";
    }

    /**
     * Validate an SSH host.
     */
    private static function validateHost(string $host): string
    {
        if ($host === '' || preg_match('/[\x00-\x1F\x7F]/', $host) === 1) {
            throw new InvalidArgumentException('SSH hosts must not be empty or contain ASCII control characters.');
        }

        return $host;
    }

    /**
     * Validate an SSH port.
     */
    private static function validatePort(int $port): int
    {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('SSH ports must be between 1 and 65535.');
        }

        return $port;
    }
}
