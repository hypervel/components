<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\ConnectionPool\PoolOptions;
use Hypervel\Tests\TestCase;

use function getenv;
use function putenv;

class ConfigTest extends TestCase
{
    public function testDefaultPoolConfigUsesTheConnectionPoolOptions(): void
    {
        $config = require __DIR__ . '/../../src/ssh/config/ssh.php';
        $poolConfig = $config['pools']['default'];
        unset($poolConfig['auth_timeout']);

        $options = PoolOptions::fromArray($poolConfig);

        $this->assertSame(0, $options->minRetainedConnections);
        $this->assertSame(2, $options->maxConnections);
        $this->assertSame(30.0, $options->heartbeatInterval);
        $this->assertSame(300.0, $options->maxLifetime);
        $this->assertNull($options->idleCheckInterval);
    }

    /**
     * Assert numeric environment values are normalized in the config definition.
     */
    public function testNumericEnvironmentValuesAreNormalized(): void
    {
        $environment = [
            'SSH_CONNECT_TIMEOUT' => '1.5',
            'SSH_AUTH_TIMEOUT' => '2.5',
            'SSH_COMMAND_TIMEOUT' => '61',
            'SSH_READ_TIMEOUT' => '31',
            'SSH_TRANSFERS_BUFFER_SIZE' => '262145',
            'SSH_TRANSFERS_CONCURRENCY' => '5',
            'SSH_MAX_POOLED_SESSIONS' => '201',
            'SSH_PER_TARGET_CONCURRENCY' => '11',
            'SSH_PER_GROUP_CONCURRENCY' => '12',
            'SSH_PER_GROUP_RATE' => '13',
            'SSH_PER_GROUP_RATE_WINDOW' => '62',
            'SSH_FANOUT_CONCURRENCY' => '51',
            'SSH_GOVERNANCE_WAIT_TIMEOUT' => '14',
            'SSH_GOVERNANCE_RATE_WAIT_TIMEOUT' => '15',
            'SSH_GOVERNANCE_SLEEP' => '251',
            'SSH_GOVERNANCE_LEASE_TTL' => '121',
            'SSH_GOVERNANCE_LEASE_REFRESH_INTERVAL' => '32',
            'SSH_RSYNC_TIMEOUT' => '3601',
        ];
        $previous = [];

        try {
            foreach ($environment as $name => $value) {
                $previous[$name] = getenv($name);
                putenv("{$name}={$value}");
            }

            $config = require __DIR__ . '/../../src/ssh/config/ssh.php';

            $this->assertSame(1.5, $config['defaults']['connect_timeout']);
            $this->assertSame(2.5, $config['defaults']['auth_timeout']);
            $this->assertSame(61, $config['defaults']['command_timeout']);
            $this->assertSame(31, $config['defaults']['read_timeout']);
            $this->assertSame(262145, $config['transfers']['buffer_size']);
            $this->assertSame(5, $config['transfers']['default_concurrency']);
            $this->assertSame(1.5, $config['pools']['default']['connect_timeout']);
            $this->assertSame(2.5, $config['pools']['default']['auth_timeout']);
            $this->assertSame(201, $config['max_pooled_sessions']);
            $this->assertSame(11, $config['governance']['per_target_concurrency']);
            $this->assertSame(12, $config['governance']['per_group_concurrency']);
            $this->assertSame(13, $config['governance']['per_group_rate']);
            $this->assertSame(62, $config['governance']['per_group_rate_window']);
            $this->assertSame(51, $config['governance']['fanout_concurrency']);
            $this->assertSame(14, $config['governance']['wait_timeout']);
            $this->assertSame(15, $config['governance']['rate_wait_timeout']);
            $this->assertSame(251, $config['governance']['sleep']);
            $this->assertSame(121, $config['governance']['lease_ttl']);
            $this->assertSame(32, $config['governance']['lease_refresh_interval']);
            $this->assertSame(3601, $config['rsync']['timeout']);
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    /**
     * Assert boolean environment values are normalized in the config definition.
     */
    public function testBooleanEnvironmentValuesAreNormalized(): void
    {
        $previous = getenv('SSH_EVENTS_CAPTURE_OUTPUT');

        try {
            foreach (['1' => true, '0' => false] as $value => $expected) {
                putenv("SSH_EVENTS_CAPTURE_OUTPUT={$value}");

                $config = require __DIR__ . '/../../src/ssh/config/ssh.php';

                $this->assertSame($expected, $config['events']['capture_output']);
            }
        } finally {
            putenv($previous === false ? 'SSH_EVENTS_CAPTURE_OUTPUT' : "SSH_EVENTS_CAPTURE_OUTPUT={$previous}");
        }
    }
}
