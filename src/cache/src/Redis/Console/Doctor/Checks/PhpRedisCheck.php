<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Console\Doctor\Checks;

use Hypervel\Cache\Redis\Console\Doctor\CheckResult;
use Hypervel\Redis\RedisRequirements;

use function extension_loaded;
use function phpversion;
use function version_compare;

/**
 * Checks that PHPRedis is installed with the version required by the tag mode.
 */
final class PhpRedisCheck implements EnvironmentCheckInterface
{
    private ?string $installedVersion = null;

    /**
     * Create a new PHPRedis check instance.
     */
    public function __construct(
        private readonly string $taggingMode,
    ) {
    }

    /**
     * Get the human-readable name of this check.
     */
    public function name(): string
    {
        return 'PHPRedis Extension';
    }

    /**
     * Run the check and return results.
     */
    public function run(): CheckResult
    {
        $result = new CheckResult;

        if (! extension_loaded('redis')) {
            $result->assert(false, 'PHPRedis extension is installed');

            return $result;
        }

        $this->installedVersion = phpversion('redis') ?: 'unknown';

        $result->assert(true, "PHPRedis extension is installed (v{$this->installedVersion})");

        $requiredVersion = $this->requiredVersion();
        $versionIsSupported = version_compare($this->installedVersion, $requiredVersion, '>=');
        $result->assert(
            $versionIsSupported,
            'PHPRedis version >= ' . $requiredVersion
        );

        return $result;
    }

    /**
     * Get details about how to fix a failed check.
     */
    public function getFixInstructions(): ?string
    {
        if (! extension_loaded('redis')) {
            return 'Install PHPRedis: pie install phpredis/phpredis';
        }

        $requiredVersion = $this->requiredVersion();

        if ($this->installedVersion !== null && version_compare($this->installedVersion, $requiredVersion, '<')) {
            return "Upgrade PHPRedis: pie install phpredis/phpredis (current: {$this->installedVersion}, required: {$requiredVersion}+)";
        }

        return null;
    }

    /**
     * Get the minimum required PHPRedis version.
     */
    private function requiredVersion(): string
    {
        return $this->taggingMode === 'any'
            ? RedisRequirements::HASH_FIELD_EXPIRATION_PHPREDIS_VERSION
            : RedisRequirements::MINIMUM_PHPREDIS_VERSION;
    }
}
