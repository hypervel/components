<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Redis\Exceptions\InvalidRedisOptionException;
use Hypervel\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use SensitiveParameter;
use Uri\Rfc3986\Uri;

use function array_filter;
use function array_key_exists;
use function array_replace;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function parse_str;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function trim;

/**
 * @internal
 */
class RedisUrlParser extends ConfigurationUrlParser
{
    public function parseConfiguration(#[SensitiveParameter] array|string $config): array
    {
        if (is_string($config) || ! isset($config['url']) || $config['url'] === '') {
            return parent::parseConfiguration($config);
        }

        $overrides = parent::parseConfiguration(['url' => $config['url']]);
        unset($config['url']);

        // Replace whole lists such as Cluster seeds, never individual list positions.
        foreach (['options', 'pool', 'cluster', 'sentinel', 'context'] as $key) {
            if (! array_key_exists($key, $overrides)) {
                continue;
            }

            $local = array_key_exists($key, $config) ? $config[$key] : [];
            $incoming = $overrides[$key];
            if (! is_array($local) || ! is_array($incoming)) {
                throw new InvalidArgumentException("Redis {$key} must be an array in both the configuration and the URL.");
            }

            $overrides[$key] = array_replace($local, $incoming);
        }

        return array_replace($config, $overrides);
    }

    protected function parseUrl(#[SensitiveParameter] string $url): array
    {
        // Bracketed PHP options belong to parse_str(), outside the RFC authority and path.
        $parts = explode('?', explode('#', $url, 2)[0], 2);
        $uri = Uri::parse($parts[0]);

        if ($uri === null) {
            throw new InvalidArgumentException('The Redis URL is malformed. Check the host and port. Percent-encode credentials or set username and password separately.');
        }

        $host = $uri->getRawHost();
        $port = $uri->getPort();
        $path = $uri->getRawPath();
        if ($host !== null && $port === null && str_ends_with($parts[0], ':' . $path)) {
            throw new InvalidArgumentException('The Redis URL is malformed. Supply a port after the colon or omit both.');
        }

        return array_filter([
            'scheme' => $uri->getRawScheme(),
            'host' => $host,
            'port' => $port,
            'user' => $uri->getRawUsername(),
            'pass' => str_contains($uri->getRawUserInfo() ?? '', ':') ? $uri->getRawPassword() : null,
            'path' => $path,
            'query' => $parts[1] ?? null,
        ], static fn ($value) => $value !== null);
    }

    protected function getPrimaryOptions(#[SensitiveParameter] array $url): array
    {
        $options = parent::getPrimaryOptions($url);

        if (! isset($options['driver'], $options['host']) || $options['host'] === '') {
            throw new InvalidArgumentException('A Redis URL must include a scheme and host.');
        }

        if (! in_array($options['driver'], ['tcp', 'tls'], true)) {
            throw new InvalidArgumentException('Use redis, rediss, valkey, valkeys, tcp or tls as the Redis URL scheme.');
        }

        $options['scheme'] = $options['driver'];
        unset($options['driver']);

        return $options;
    }

    protected function getQueryOptions(#[SensitiveParameter] array $url): array
    {
        if (! isset($url['query'])) {
            return [];
        }

        parse_str($url['query'], $query);

        if (array_key_exists('scheme', $query)) {
            throw new InvalidArgumentException('Set the Redis URL scheme before the host and remove the scheme query parameter.');
        }

        if (array_key_exists('database', $query) && $this->getDatabase($url) !== null) {
            throw new InvalidArgumentException('Specify the Redis database only once in the URL path or query.');
        }

        $options = [];
        foreach ($query as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Use named Redis URL parameters instead of numeric keys.');
            }

            if ($key === 'options' && is_array($value)) {
                foreach ($value as $option => $setting) {
                    if (! is_string($setting) || $option === 'prefix') {
                        continue;
                    }

                    if ($option === 'read_timeout' || $option === 'compression_level') {
                        if (trim($setting) !== $setting || ($option === 'read_timeout' && str_starts_with($setting, '-'))) {
                            throw new InvalidRedisOptionException("Invalid Redis URL option [{$option}].");
                        }
                        $value[$option] = $this->parseStringsToNativeTypes($setting);
                    } elseif ($setting === 'true' || $setting === 'false') {
                        $value[$option] = $setting === 'true';
                    }
                }
                $options[$key] = $value;
                continue;
            }

            // JSON decoding accepts whitespace and -0 before the decimal checks can reject them.
            $options[$key] = $key === 'database' || $key === 'port'
                ? $value
                : $this->parseStringsToNativeTypes($value);
        }

        return $options;
    }
}
