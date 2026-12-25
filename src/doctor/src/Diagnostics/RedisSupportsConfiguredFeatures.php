<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Cache\TagMode;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\ActiveDrivers;
use Hypervel\Doctor\Support\Configured;
use Hypervel\Doctor\Support\Details;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Redis\RedisRequirements;
use Hypervel\Support\Facades\Redis;
use Throwable;

use function phpversion;
use function sprintf;
use function version_compare;

class RedisSupportsConfiguredFeatures extends Diagnostic
{
    public string $name = 'Redis supports configured features';

    public string $group = 'cache';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'not-configured' => 'The application is not using Redis-backed cache, queue, or session storage.',
            'unsupported' => Message::make(
                summary: 'The Redis client or server does not meet the configured feature requirements.',
                remediation: 'Install compatible phpredis and Redis/Valkey versions, or disable the features that require them.',
            )->link(Link::docs('redis', 'configuration')),
            'supported' => 'Redis meets the configured client and feature version requirements.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        if (RedisConnections::selectors() === []) {
            return $this->skip('not-configured');
        }

        $version = phpversion('redis') ?: '0';

        if (version_compare($version, RedisRequirements::MINIMUM_PHPREDIS_VERSION, '<')) {
            return $this->fail('unsupported')->withDetails(sprintf(
                'Redis requires phpredis >= %s (installed: %s).',
                RedisRequirements::MINIMUM_PHPREDIS_VERSION,
                $version,
            ));
        }

        $selectors = $this->featureSelectors();

        if ($selectors === []) {
            return $this->pass('supported');
        }

        if (($error = RedisRequirements::hashFieldExpirationClientError($version)) !== null) {
            return $this->fail('unsupported')->withDetails($error);
        }

        [$connections, $failures] = RedisConnections::resolve($selectors);

        foreach ($connections as $connection) {
            try {
                $info = RedisRequirements::serverInfo(Redis::connection($connection));
                $error = RedisRequirements::hashFieldExpirationServerError($info);

                if ($error !== null) {
                    $failures[$connection] = $error;
                }
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                $failures[$connection] = $e->getMessage();
            }
        }

        if ($failures !== []) {
            return $this->fail('unsupported')
                ->withDetails(Details::failures($failures));
        }

        return $this->pass('supported');
    }

    /**
     * Get the configuration keys selecting connections that need hash field expiration.
     *
     * @return list<string>
     */
    private function featureSelectors(): array
    {
        $keys = [];
        $default = Configured::string('cache.default');

        foreach ($default === null ? [] : ActiveDrivers::cacheStores($default) as $store) {
            $configuration = Configured::array("cache.stores.{$store}");

            if ($store === 'null' || ($configuration['driver'] ?? null) !== 'redis') {
                continue;
            }

            $mode = $configuration['tag_mode'] ?? TagMode::All;
            $mode = $mode instanceof TagMode ? $mode : TagMode::fromConfig($mode);

            if ($mode === TagMode::Any) {
                $keys[] = "cache.stores.{$store}.connection";
            }
        }

        if (Configured::string('session.driver') === 'redis' && config()->boolean('session.track_user_sessions')) {
            $keys[] = 'session.connection';
        }

        return $keys;
    }
}
