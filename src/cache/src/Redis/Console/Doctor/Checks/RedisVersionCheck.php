<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisRequirements;
use Throwable;

use function version_compare;

/**
 * Checks that Redis/Valkey version meets requirements.
 *
 * For any mode: Requires hash-field expiration commands including HSETEX and HEXPIRE.
 * For all mode: Any version is acceptable (just verifies connection).
 */
final class RedisVersionCheck implements EnvironmentCheckInterface
{
    private ?string $serviceName = null;

    private ?string $serviceVersion = null;

    private bool $connectionFailed = false;

    /**
     * Create a new Redis version check instance.
     */
    public function __construct(
        private readonly RedisProxy $redis,
        private readonly string $taggingMode,
    ) {
    }

    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Redis/Valkey Version';
    }

    /**
     * Run the check and return results.
     */
    public function run(): CheckResult
    {
        $result = new CheckResult;

        try {
            $info = RedisRequirements::serverInfo($this->redis);

            if (isset($info['valkey_version'])) {
                $this->serviceName = 'Valkey';
                $this->serviceVersion = $info['valkey_version'];
                $requiredVersion = RedisRequirements::HASH_FIELD_EXPIRATION_VALKEY_VERSION;
            } elseif (isset($info['redis_version'])) {
                $this->serviceName = 'Redis';
                $this->serviceVersion = $info['redis_version'];
                $requiredVersion = RedisRequirements::HASH_FIELD_EXPIRATION_REDIS_VERSION;
            } else {
                $result->assert(false, 'Could not determine Redis/Valkey version');

                return $result;
            }

            $result->assert(true, "{$this->serviceName} server is reachable (v{$this->serviceVersion})");

            // Version requirement only applies to any mode
            if ($this->taggingMode === 'any') {
                $versionIsSupported = RedisRequirements::hashFieldExpirationServerError($info) === null;
                $result->assert(
                    $versionIsSupported,
                    "{$this->serviceName} version >= {$requiredVersion} (required for any tagging mode)"
                );
            } else {
                $result->assert(
                    true,
                    "{$this->serviceName} version check skipped (all mode has no version requirement)"
                );
            }
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->connectionFailed = true;
            $result->assert(false, 'Redis/Valkey server is reachable: ' . $exception->getMessage());
        }

        return $result;
    }

    /**
     * Get details about how to fix a failed check.
     */
    public function getFixInstructions(): ?string
    {
        if ($this->connectionFailed) {
            return 'Ensure Redis/Valkey server is running and accessible';
        }

        if ($this->taggingMode !== 'any') {
            return null;
        }

        if ($this->serviceName === 'Redis' && $this->serviceVersion !== null) {
            if (version_compare($this->serviceVersion, RedisRequirements::HASH_FIELD_EXPIRATION_REDIS_VERSION, '<')) {
                return 'Upgrade to Redis ' . RedisRequirements::HASH_FIELD_EXPIRATION_REDIS_VERSION . '+ or Valkey ' . RedisRequirements::HASH_FIELD_EXPIRATION_VALKEY_VERSION . '+ for any tagging mode';
            }
        }

        if ($this->serviceName === 'Valkey' && $this->serviceVersion !== null) {
            if (version_compare($this->serviceVersion, RedisRequirements::HASH_FIELD_EXPIRATION_VALKEY_VERSION, '<')) {
                return 'Upgrade to Valkey ' . RedisRequirements::HASH_FIELD_EXPIRATION_VALKEY_VERSION . '+ for any tagging mode';
            }
        }

        return null;
    }
}
