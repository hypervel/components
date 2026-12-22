<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Redis\RedisConnection;
use Hypervel\Redis\RedisRequirements;
use Throwable;

use function bin2hex;
use function random_bytes;

/**
 * Checks that hash-field expiration commands are available.
 *
 * Any tag mode depends on Redis/Valkey hash-field expiration commands:
 * HSETEX for tagged writes and HEXPIRE when plain touch updates tagged keys.
 *
 * For all mode, this check is skipped (hash-field expiration is not needed).
 */
final class HashFieldExpirationCheck implements EnvironmentCheckInterface
{
    private bool $available = false;

    /**
     * Create a new hash-field expiration check instance.
     */
    public function __construct(
        private readonly RedisConnection $redis,
        private readonly string $taggingMode,
    ) {
    }

    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'Hash Field Expiration Commands';
    }

    /**
     * Run the check and return results.
     */
    public function run(): CheckResult
    {
        $result = new CheckResult;

        if ($this->taggingMode === 'all') {
            $result->assert(true, 'Hash-field expiration check skipped (not required for all mode)');

            return $result;
        }

        $testKey = 'erc:doctor:hash-field-expiration-test:' . bin2hex(random_bytes(4));

        try {
            $hsetexResult = $this->redis->hsetex($testKey, ['field' => '1'], ['EX' => 60]);
            $hexpireResult = $this->redis->hexpire($testKey, 60, ['field']);

            $this->available = $hsetexResult !== false && $hexpireResult !== false;
            $result->assert($this->available, 'HSETEX and HEXPIRE commands are available');
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            $this->available = false;
            $result->assert(false, 'HSETEX and HEXPIRE commands are available');
        } finally {
            try {
                $this->redis->del($testKey);
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                // The probe expires on its own if deletion fails.
            }
        }

        return $result;
    }

    /**
     * Get details about how to fix a failed check.
     */
    public function getFixInstructions(): ?string
    {
        if ($this->taggingMode === 'all') {
            return null;
        }

        if (! $this->available) {
            return 'Any tagging mode requires Redis ' . RedisRequirements::HASH_FIELD_EXPIRATION_REDIS_VERSION
                . '+ or Valkey ' . RedisRequirements::HASH_FIELD_EXPIRATION_VALKEY_VERSION
                . '+ for hash-field expiration commands such as HSETEX and HEXPIRE. Upgrade your Redis/Valkey server, or switch to all tagging mode.';
        }

        return null;
    }
}
