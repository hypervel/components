<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Testbench\Foundation\Env;
use Hypervel\Tests\TestCase;

use function dirname;

class ConfigTest extends TestCase
{
    public function testCastsEnvironmentValuesAtTheConfigBoundary(): void
    {
        $config = $this->configWithEnvironment([
            'TENANCY_RLS_ENABLED' => '1',
            'TENANCY_DATA_OPERATIONS_SQS_VISIBILITY_TIMEOUT' => '3900',
        ]);

        $this->assertTrue($config['rls']['enabled']);
        $this->assertSame(3900, $config['data_operations']['sqs_visibility_timeout']);
    }

    public function testKeepsAnUnsetVisibilityTimeoutNull(): void
    {
        $config = $this->configWithEnvironment([
            'TENANCY_DATA_OPERATIONS_SQS_VISIBILITY_TIMEOUT' => null,
        ]);

        $this->assertNull($config['data_operations']['sqs_visibility_timeout']);
    }

    /**
     * Load the package configuration with the given environment values, where null unsets a value.
     *
     * @param array<string, null|string> $environment
     * @return array<string, mixed>
     */
    protected function configWithEnvironment(array $environment): array
    {
        $previous = [];

        foreach ($environment as $key => $value) {
            $previous[$key] = Env::has($key) ? Env::get($key) : null;

            if ($value === null) {
                Env::forget($key);
            } else {
                Env::set($key, $value);
            }
        }

        try {
            return require dirname(__DIR__, 2) . '/src/tenancy/config/tenancy.php';
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    Env::forget($key);
                } else {
                    Env::set($key, (string) $value);
                }
            }
        }
    }
}
