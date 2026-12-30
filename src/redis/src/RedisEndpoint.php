<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Support\Number;
use SensitiveParameter;
use Uri\Rfc3986\Uri;

use function filter_var;
use function is_array;
use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function substr;

/** @internal */
class RedisEndpoint
{
    public static function tryParsePort(mixed $value): ?int
    {
        $port = Number::tryParseNonNegativeInteger($value);

        return $port !== null && $port > 0 && $port <= 65535 ? $port : null;
    }

    public static function tryParseHost(#[SensitiveParameter] mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        if (str_contains($value, ':')) {
            $address = str_starts_with($value, '[') && str_ends_with($value, ']')
                ? substr($value, 1, -1)
                : $value;

            return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? null : "[{$address}]";
        }

        return preg_match('~[\x00-\x20\x7f/?#@\[\]\x5c]~', $value) === 1 ? null : $value;
    }

    /** @return null|array{host: string, port: int, scheme: ?string} */
    public static function tryParseNode(#[SensitiveParameter] mixed $node, ?int $defaultPort = null): ?array
    {
        if (! is_string($node) || $node === '') {
            return null;
        }

        $explicit = str_contains($node, '://');
        $uri = Uri::parse($explicit ? $node : "tcp://{$node}");

        if ($uri === null || str_ends_with($node, ':') || $uri->getRawUserInfo() !== null || $uri->getRawPath() !== ''
            || $uri->getRawQuery() !== null || $uri->getRawFragment() !== null) {
            return null;
        }

        $host = self::tryParseHost($uri->getRawHost());
        $port = self::tryParsePort($uri->getPort() ?? $defaultPort);

        if ($host === null || $port === null) {
            return null;
        }

        return ['host' => $host, 'port' => $port, 'scheme' => $explicit ? $uri->getScheme() : null];
    }

    /** @return null|array{string, int} */
    public static function tryParseMaster(#[SensitiveParameter] mixed $master): ?array
    {
        if (! is_array($master)) {
            return null;
        }

        $host = self::tryParseHost($master[0] ?? null);
        $port = self::tryParsePort($master[1] ?? null);

        return $host !== null && $port !== null ? [$host, $port] : null;
    }
}
