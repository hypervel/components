<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Cache\Redis\ReplicaConnection;
use Hypervel\Cache\Redis\TagIndex;
use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Details;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisManager;
use Hypervel\Redis\RedisRequirements;
use InvalidArgumentException;
use Throwable;

use function array_keys;
use function implode;
use function is_string;
use function phpversion;

#[DiagnosticMetadata(group: 'redis', name: 'Redis supports configured features')]
final class RedisSupportsConfiguredFeatures extends Diagnostic
{
    public function __construct(
        private readonly Repository $config,
        private readonly RedisConnections $redisConnections,
        private readonly RedisManager $redis,
        private readonly RedisConfig $redisConfig,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'not-configured' => 'No active driver selects a Redis connection.',
            'unsupported' => Message::make(
                summary: 'The Redis client or server does not meet the configured feature requirements.',
                remediation: 'Correct the reported settings or upgrade the client or server to meet the feature requirements.',
            )->link(Link::docs('redis', 'requirements')),
            'supported' => 'Redis meets the configured client and feature version requirements.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        [$connections, $failures] = $this->redisConnections->resolve();

        if ($connections === [] && $failures === []) {
            return $this->skip('not-configured');
        }

        if (($error = RedisRequirements::clientError(phpversion('redis'))) !== null) {
            return $this->fail('unsupported')->withDetails($error);
        }

        foreach ($connections as $name => $uses) {
            $connection = (string) $name;
            $features = [];
            $indexed = [];
            $primary = null;

            foreach ($uses as $key => $use) {
                if ($use['primary']) {
                    $primary ??= $key;
                }

                $store = $use['store'];
                try {
                    if ($store !== null) {
                        $setting = "cache.stores.{$store}";
                        $config = $this->config->array('cache.stores')[$store] ?? [];
                        if (RedisStore::indexesTags($config)) {
                            $features[] = "cache tags on [{$store}]";
                            $indexed[$store] = $config;
                        }

                        $setting .= '.replica_connection';
                        if (is_string($config['replica_connection'] ?? null)) {
                            (new ReplicaConnection($this->redisConfig, $config['replica_connection']))->resolve($connection);
                        }
                    } elseif ($key === 'session.connection') {
                        $setting = 'session.track_user_sessions';
                        if ($this->config->boolean($setting)) {
                            $features[] = 'user session tracking';
                        }
                    }
                } catch (InvalidArgumentException $exception) {
                    $failures[$setting] = $exception->getMessage();
                }
            }

            try {
                $redis = $this->redis->connection($connection);
                if ($primary !== null) {
                    $redis->ensurePrimaryReads($primary);
                }

                if ($indexed !== [] && $redis->isCluster()) {
                    $clientPrefix = $redis->keyPrefix();
                    foreach ($indexed as $store => $config) {
                        try {
                            TagIndex::usesSingleSlot($clientPrefix . ($config['prefix'] ?? $this->config->string('cache.prefix')));
                        } catch (InvalidArgumentException $exception) {
                            $failures["cache.stores.{$store}.prefix"] = $exception->getMessage();
                        }
                    }
                }

                $error = RedisRequirements::connectionError($redis, hashFieldExpiration: $features !== [], indexed: $indexed !== []);
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                $error = $e->getMessage();
            }

            if ($error !== null) {
                $failures[$connection] = implode(', ', $features ?: array_keys($uses)) . ' — ' . $error;
            }
        }

        if ($failures !== []) {
            return $this->fail('unsupported')
                ->withDetails(Details::failures($failures));
        }

        return $this->pass('supported');
    }
}
