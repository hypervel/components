<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Hypervel\Sanctum\Sanctum;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function dirname;

class SanctumConfigTest extends TestCase
{
    public function testCacheIntervalsAreLoadedAsIntegersFromEnvironment(): void
    {
        $config = $this->loadConfigWithEnvironmentValues([
            'SANCTUM_CACHE_TTL' => '600',
            'SANCTUM_LAST_USED_AT_UPDATE_INTERVAL' => '0120',
        ]);

        $this->assertSame(600, $config['cache']['ttl']);
        $this->assertSame(120, $config['cache']['last_used_at_update_interval']);
    }

    #[TestWith(['1', true])]
    #[TestWith(['no', false])]
    public function testBooleanEnvironmentValuesAreLoadedAsBooleans(string $enabled, bool $expected): void
    {
        $config = $this->loadConfigWithEnvironmentValues([
            'SANCTUM_LAST_USED_AT' => '0',
            'SANCTUM_CACHE_ENABLED' => $enabled,
        ]);

        $this->assertFalse($config['last_used_at']);
        $this->assertSame($expected, $config['cache']['enabled']);
    }

    #[TestWith(['5m', 'true'])]
    #[TestWith(['true', 'not-an-interval'])]
    public function testInvalidCacheDurationsCannotBecomeValidSeconds(string $ttl, string $interval): void
    {
        $config = $this->loadConfigWithEnvironmentValues([
            'SANCTUM_CACHE_TTL' => $ttl,
            'SANCTUM_LAST_USED_AT_UPDATE_INTERVAL' => $interval,
        ]);

        $this->assertNull($config['cache']['ttl']);
        $this->assertNull($config['cache']['last_used_at_update_interval']);
    }

    public function testNullStatefulDomainsDoNotCrashConfigLoading(): void
    {
        $config = $this->loadConfigWithEnvironmentValues([
            'SANCTUM_STATEFUL_DOMAINS' => '(null)',
        ]);

        $this->assertSame([''], $config['stateful_domains']);
    }

    public function testDefaultStatefulDomainsIncludeTheApplicationUrlPort(): void
    {
        config()->set('app.url', 'http://localhost:8000');

        $config = $this->loadConfigWithEnvironmentValues([
            'SANCTUM_STATEFUL_DOMAINS' => null,
        ]);

        $this->assertContains('localhost:8000', $config['stateful_domains']);
    }

    public function testRouteDefaultsAreDeclared(): void
    {
        $config = $this->loadConfigWithEnvironmentValues([
            'SANCTUM_CACHE_TTL' => null,
            'SANCTUM_CACHE_PREFIX' => null,
            'SANCTUM_LAST_USED_AT_UPDATE_INTERVAL' => null,
        ]);

        $this->assertTrue($config['routes']);
        $this->assertSame('sanctum', $config['prefix']);
        $this->assertSame(Sanctum::DEFAULT_CACHE_TTL, $config['cache']['ttl']);
        $this->assertSame(Sanctum::DEFAULT_CACHE_PREFIX, $config['cache']['prefix']);
        $this->assertSame(
            Sanctum::DEFAULT_LAST_USED_AT_UPDATE_INTERVAL,
            $config['cache']['last_used_at_update_interval'],
        );
    }

    /**
     * Load the Sanctum configuration with temporary environment values.
     *
     * @param array<string, null|string> $environment
     * @return array<string, mixed>
     */
    private function loadConfigWithEnvironmentValues(array $environment): array
    {
        return $this->withEnvironmentValues(
            $environment,
            fn (): array => require dirname(__DIR__, 2) . '/src/sanctum/config/sanctum.php',
        );
    }
}
