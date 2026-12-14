<?php

declare(strict_types=1);

namespace Hypervel\Tests\Session;

use Hypervel\Session\SessionManager;
use Hypervel\Support\Env;
use Hypervel\Testbench\TestCase;

use function array_key_exists;
use function dirname;
use function getenv;
use function putenv;

class SessionConfigTest extends TestCase
{
    public function testBooleanOptionsAreLoadedAsBooleansFromEnvironment(): void
    {
        $originalValues = $this->setEnvironmentVariables([
            'SESSION_ENCRYPT' => '1',
            'SESSION_EXPIRE_ON_CLOSE' => '0',
            'SESSION_BLOCK' => '1',
            'SESSION_TRACK_USER_SESSIONS' => '1',
            'SESSION_BLOCK_LOCK_SECONDS' => '45',
            'SESSION_BLOCK_WAIT_SECONDS' => '12',
            'SESSION_SECURE_COOKIE' => '0',
            'SESSION_HTTP_ONLY' => '0',
            'SESSION_PARTITIONED_COOKIE' => '1',
        ]);

        try {
            Env::flushRepository();

            $config = require dirname(__DIR__, 2) . '/src/foundation/config/session.php';

            $this->assertTrue($config['encrypt']);
            $this->assertFalse($config['expire_on_close']);
            $this->assertTrue($config['block']);
            $this->assertTrue($config['track_user_sessions']);
            $this->assertSame(45, $config['block_lock_seconds']);
            $this->assertSame(12, $config['block_wait_seconds']);
            $this->assertFalse($config['secure']);
            $this->assertFalse($config['http_only']);
            $this->assertTrue($config['partitioned']);
        } finally {
            $this->restoreEnvironmentVariables($originalValues);
            Env::flushRepository();
        }
    }

    public function testSessionConfigurationDeclaresCanonicalDefaults(): void
    {
        $originalValues = $this->setEnvironmentVariables([
            'APP_ID' => 'session_config_test',
            'SESSION_PREFIX' => null,
            'SESSION_STORE' => 'obsolete',
            'SESSION_TRACK_USER_SESSIONS' => null,
            'SESSION_BLOCK' => null,
            'SESSION_BLOCK_STORE' => null,
            'SESSION_BLOCK_LOCK_SECONDS' => null,
            'SESSION_BLOCK_WAIT_SECONDS' => null,
            'SESSION_SECURE_COOKIE' => null,
        ]);

        try {
            Env::flushRepository();

            $config = require dirname(__DIR__, 2) . '/src/foundation/config/session.php';

            $this->assertSame('session_config_test_session:', $config['prefix']);
            $this->assertFalse($config['track_user_sessions']);
            $this->assertArrayNotHasKey('store', $config);
            $this->assertFalse($config['block']);
            $this->assertNull($config['block_store']);
            $this->assertSame(10, $config['block_lock_seconds']);
            $this->assertSame(10, $config['block_wait_seconds']);
            $this->assertNull($config['secure']);
            $this->assertSame('json', $config['serialization']);

            $database = require dirname(__DIR__, 2) . '/src/foundation/config/database.php';
            $this->assertArrayHasKey(SessionManager::DEFAULT_REDIS_CONNECTION, $database['redis']);
        } finally {
            $this->restoreEnvironmentVariables($originalValues);
            Env::flushRepository();
        }
    }

    /**
     * Set the given environment variables.
     *
     * @param array<string, null|string> $values
     * @return array<string, array{putenv: false|string, server_exists: bool, server: mixed, env_exists: bool, env: mixed}>
     */
    private function setEnvironmentVariables(array $values): array
    {
        $originalValues = [];

        foreach ($values as $key => $value) {
            $originalValues[$key] = [
                'putenv' => getenv($key),
                'server_exists' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
                'env_exists' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
            ];

            unset($_SERVER[$key], $_ENV[$key]);
            $value === null ? putenv($key) : putenv("{$key}={$value}");
        }

        return $originalValues;
    }

    /**
     * Restore the given environment variables.
     *
     * @param array<string, array{putenv: false|string, server_exists: bool, server: mixed, env_exists: bool, env: mixed}> $originalValues
     */
    private function restoreEnvironmentVariables(array $originalValues): void
    {
        foreach ($originalValues as $key => $value) {
            $value['putenv'] === false
                ? putenv($key)
                : putenv("{$key}={$value['putenv']}");

            if ($value['server_exists']) {
                $_SERVER[$key] = $value['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($value['env_exists']) {
                $_ENV[$key] = $value['env'];
            } else {
                unset($_ENV[$key]);
            }
        }
    }
}
