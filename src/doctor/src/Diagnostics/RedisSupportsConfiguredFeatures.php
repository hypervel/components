<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Hypervel\Cache\TagMode;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\Details;
use Hypervel\Doctor\Support\RedisConnections;
use Hypervel\Redis\RedisManager;
use Hypervel\Redis\RedisRequirements;
use InvalidArgumentException;
use Throwable;

use function array_keys;
use function implode;
use function is_string;
use function phpversion;

final class RedisSupportsConfiguredFeatures extends Diagnostic
{
    public string $name = 'Redis supports configured features';

    public string $group = 'redis';

    public function __construct(
        private readonly Repository $config,
        private readonly RedisConnections $redisConnections,
        private readonly RedisManager $redis,
    ) {
        parent::__construct();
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

            foreach ($uses as $key => $store) {
                try {
                    if ($store !== null) {
                        $mode = $this->config->array('cache.stores')[$store]['tag_mode'] ?? null;
                        if (is_string($mode)) {
                            $mode = TagMode::fromConfig($mode);
                        } elseif ($mode !== null && ! $mode instanceof TagMode) {
                            throw new InvalidArgumentException('Expected a cache tag mode or null.');
                        }

                        if ($mode === TagMode::Any) {
                            $features[] = "cache tags on [{$store}]";
                        }
                    } elseif ($key === 'session.connection' && $this->config->boolean('session.track_user_sessions')) {
                        $features[] = 'user session tracking';
                    }
                } catch (InvalidArgumentException $exception) {
                    $setting = $store === null ? 'session.track_user_sessions' : "cache.stores.{$store}.tag_mode";
                    $failures[$setting] = $exception->getMessage();
                }
            }

            try {
                $info = RedisRequirements::serverInfo($this->redis->connection($connection));
                $error = RedisRequirements::serverError($info, hashFieldExpiration: $features !== []);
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
