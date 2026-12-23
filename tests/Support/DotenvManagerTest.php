<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Repository\Adapter\AdapterInterface;
use Hypervel\Support\DotenvManager;
use Hypervel\Support\Env;
use Hypervel\Tests\TestCase;
use PhpOption\Option;
use PhpOption\Some;

class DotenvManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // DotenvManager::load() is a one-shot method that returns early when
        // cachedValues is already set. In the full suite, ClassLoader::init()
        // calls load() during Testbench bootstrap, so our test's load() call
        // would be a no-op. flushState() clears all static state so load() works fresh.
        DotenvManager::flushState();
    }

    protected function tearDown(): void
    {
        // Flush so we don't leak test env vars or custom adapters into
        // subsequent tests. Env::flushState() clears custom adapters too.
        DotenvManager::flushState();
        Env::flushState();

        parent::tearDown();
    }

    public function testLoad(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);

        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));
    }

    public function testLoadedVariableNamesExcludeExternalValuesAndFollowReloads(): void
    {
        $originalVersion = $_ENV['TEST_VERSION'] ?? null;
        $_ENV['TEST_VERSION'] = 'external';

        try {
            $this->assertSame([], DotenvManager::getLoadedVariableNames());

            DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);

            $this->assertSame(['OLD_FLAG', 'SW_VERSION', '12345'], DotenvManager::getLoadedVariableNames());
            $this->assertSame('external', Env::get('TEST_VERSION'));

            DotenvManager::reload([__DIR__ . '/Fixtures/envs/newEnv']);

            $this->assertSame(['NEW_FLAG', 'SW_VERSION'], DotenvManager::getLoadedVariableNames());
            $this->assertNull(Env::get('12345'));
            $this->assertSame('external', Env::get('TEST_VERSION'));
        } finally {
            if ($originalVersion === null) {
                unset($_ENV['TEST_VERSION']);
            } else {
                $_ENV['TEST_VERSION'] = $originalVersion;
            }
        }
    }

    public function testLoadIsIdempotent(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        DotenvManager::load([__DIR__ . '/Fixtures/envs/newEnv']);

        // Second load is ignored — still has old values.
        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));
    }

    public function testReload(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));

        DotenvManager::reload([__DIR__ . '/Fixtures/envs/newEnv']);
        $this->assertSame('2.0', env('TEST_VERSION'));
        $this->assertNull(env('OLD_FLAG'));
        $this->assertTrue(env('NEW_FLAG'));
    }

    public function testReloadDeletesRemovedKeys(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        $this->assertTrue(env('OLD_FLAG'));

        DotenvManager::reload([__DIR__ . '/Fixtures/envs/newEnv']);

        // OLD_FLAG exists in oldEnv but not in newEnv — must be deleted.
        $this->assertNull(env('OLD_FLAG'));
    }

    public function testReloadWithoutPriorLoadSafelyLoads(): void
    {
        DotenvManager::reload([__DIR__ . '/Fixtures/envs/oldEnv']);

        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));
    }

    public function testReloadUsesEnvRepository(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        DotenvManager::reload([__DIR__ . '/Fixtures/envs/newEnv']);

        // Values loaded via DotenvManager must be readable via Env::get(),
        // confirming both use the same repository.
        $this->assertSame('2.0', Env::get('TEST_VERSION'));
        $this->assertTrue(Env::get('NEW_FLAG'));
    }

    public function testFlushStateClearsLoadedValues(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        $this->assertSame('1.0', env('TEST_VERSION'));

        DotenvManager::flushState();

        // After flush, the env vars are removed.
        $this->assertNull(env('TEST_VERSION'));
    }

    public function testReloadClearsCustomAdapterValues(): void
    {
        // Register a custom adapter that writes to a shared store.
        $adapter = DotenvManagerTestAdapter::makeWithStore();
        Env::extend(fn () => $adapter);

        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);

        // Custom adapter received the values during load.
        $store = $adapter->getStore();
        $this->assertArrayHasKey('TEST_VERSION', $store);
        $this->assertSame('1.0', $store['TEST_VERSION']);

        DotenvManager::reload([__DIR__ . '/Fixtures/envs/newEnv']);

        // After reload, the old key was deleted from the custom adapter
        // and the new value was written.
        $store = $adapter->getStore();
        $this->assertSame('2.0', $store['TEST_VERSION']);
        $this->assertArrayNotHasKey('OLD_FLAG', $store);
    }

    public function testEnvDefaultValue(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);

        $this->assertSame('fallback', env('NONEXISTENT_KEY', 'fallback'));
        $this->assertNull(env('NONEXISTENT_KEY'));
    }

    public function testLoadWithNameParameter(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv'], '.env.testing');

        $this->assertSame('named_value', env('NAMED_KEY'));
    }

    public function testReloadWithNameParameter(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        $this->assertSame('1.0', env('TEST_VERSION'));

        DotenvManager::reload([__DIR__ . '/Fixtures/envs/oldEnv'], '.env.testing');
        $this->assertSame('named_value', env('NAMED_KEY'));
        $this->assertNull(env('TEST_VERSION'));
    }

    public function testSafeLoadWithValidFile(): void
    {
        DotenvManager::safeLoad([__DIR__ . '/Fixtures/envs/oldEnv']);

        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));
    }

    public function testSafeLoadWithMissingFileDoesNotThrow(): void
    {
        DotenvManager::safeLoad([__DIR__ . '/Fixtures/envs/nonexistent']);

        // No exception, and no values loaded.
        $this->assertNull(env('TEST_VERSION'));
    }

    public function testSafeLoadIsIdempotent(): void
    {
        DotenvManager::safeLoad([__DIR__ . '/Fixtures/envs/oldEnv']);
        DotenvManager::safeLoad([__DIR__ . '/Fixtures/envs/newEnv']);

        // Second call is ignored — still has old values.
        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));
    }

    public function testSafeLoadWithNameParameter(): void
    {
        DotenvManager::safeLoad([__DIR__ . '/Fixtures/envs/oldEnv'], '.env.testing');

        $this->assertSame('named_value', env('NAMED_KEY'));
    }

    public function testSafeLoadPopulatesCachedValuesForReload(): void
    {
        DotenvManager::safeLoad([__DIR__ . '/Fixtures/envs/oldEnv']);
        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));

        // Reload should clean up keys loaded by safeLoad.
        DotenvManager::reload([__DIR__ . '/Fixtures/envs/newEnv']);
        $this->assertSame('2.0', env('TEST_VERSION'));
        $this->assertNull(env('OLD_FLAG'));
        $this->assertTrue(env('NEW_FLAG'));
    }

    public function testReloadTreatsAMissingFileAsAnEmptyEnvironment(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);
        $this->assertSame('1.0', env('TEST_VERSION'));
        $this->assertTrue(env('OLD_FLAG'));

        DotenvManager::reload([__DIR__ . '/Fixtures/envs/nonexistent']);

        $this->assertNull(env('TEST_VERSION'));
        $this->assertNull(env('OLD_FLAG'));
    }

    public function testMalformedReloadClearsThePreviousEnvironmentBeforeFailing(): void
    {
        DotenvManager::load([__DIR__ . '/Fixtures/envs/oldEnv']);

        try {
            DotenvManager::reload([__DIR__ . '/Fixtures/envs/malformed']);
            $this->fail('Expected the malformed environment file to fail.');
        } catch (InvalidFileException) {
            $this->assertNull(env('TEST_VERSION'));
            $this->assertNull(env('OLD_FLAG'));
        }
    }
}

/**
 * A test adapter that stores values in an internal array.
 */
class DotenvManagerTestAdapter implements AdapterInterface
{
    /** @var array<string, string> */
    private array $store = [];

    public static function create()
    {
        return Some::create(new self);
    }

    public static function makeWithStore(): self
    {
        return new self;
    }

    /** @return array<string, string> */
    public function getStore(): array
    {
        return $this->store;
    }

    public function read(string $name)
    {
        return Option::fromArraysValue($this->store, $name);
    }

    public function write(string $name, string $value)
    {
        $this->store[$name] = $value;

        return true;
    }

    public function delete(string $name)
    {
        unset($this->store[$name]);

        return true;
    }
}
