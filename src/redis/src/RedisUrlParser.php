<?php

declare(strict_types=1);

namespace Hypervel\Redis;

use Hypervel\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use SensitiveParameter;

use function array_key_exists;
use function in_array;

/**
 * @internal
 */
class RedisUrlParser extends ConfigurationUrlParser
{
    protected function getPrimaryOptions(#[SensitiveParameter] array $url): array
    {
        $options = parent::getPrimaryOptions($url);

        if (! isset($options['driver'], $options['host'])) {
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
        $query = parent::getQueryOptions($url);

        if (array_key_exists('scheme', $query)) {
            throw new InvalidArgumentException('Set the Redis URL scheme before the host and remove the scheme query parameter.');
        }

        if (array_key_exists('database', $query) && $this->getDatabase($url) !== null) {
            throw new InvalidArgumentException('Specify the Redis database only once in the URL path or query.');
        }

        return $query;
    }
}
