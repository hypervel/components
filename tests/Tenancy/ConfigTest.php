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

    public function testLoadsResolverOriginRolePlatformDomainAndDefaultsFromEnvironment(): void
    {
        $defaults = $this->configWithEnvironment([
            'TENANCY_APP_RESOLVER' => null,
            'TENANCY_URL_ORIGIN_ROLE' => null,
            'TENANCY_PLATFORM_BASE_DOMAIN' => null,
            'TENANCY_DATA_OPERATIONS_CONNECTION' => null,
        ]);

        $this->assertSame('domain', $defaults['roles']['app']['resolver']);
        $this->assertSame('app', $defaults['urls']['origin_role']);
        $this->assertSame([], $defaults['domains']['platform_domains']);
        $this->assertSame([], $defaults['schema']['global_tables']);
        $this->assertSame('tenancy-data', $defaults['data_operations']['connection']);

        $domainConfigured = $this->configWithEnvironment([
            'TENANCY_APP_RESOLVER' => 'domain',
            'TENANCY_URL_ORIGIN_ROLE' => 'app',
            'TENANCY_PLATFORM_BASE_DOMAIN' => 'app.example.com',
        ]);

        $this->assertSame([
            'app' => [
                'base_domain' => 'app.example.com',
                'role' => 'app',
                'primary' => true,
            ],
        ], $domainConfigured['domains']['platform_domains']);

        $pathConfigured = $this->configWithEnvironment([
            'TENANCY_APP_RESOLVER' => 'path',
            'TENANCY_URL_ORIGIN_ROLE' => 'null',
            'TENANCY_PLATFORM_BASE_DOMAIN' => '',
        ]);

        $this->assertSame('path', $pathConfigured['roles']['app']['resolver']);
        $this->assertSame('domain', $pathConfigured['roles']['central']['resolver']);
        $this->assertNull($pathConfigured['urls']['origin_role']);
        $this->assertSame([], $pathConfigured['domains']['platform_domains']);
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
