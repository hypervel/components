<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use DateInterval;
use DateTimeImmutable;
use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Console\CommandMutex;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use InvalidArgumentException;

class CommandMutexTest extends TestCase
{
    protected CommandMutex $mutex;

    protected Command $command;

    private CacheManager $cache;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = CoordinationCache::make();
        $this->mutex = new CommandMutex($this->cache);
        $this->command = new class extends Command {
            protected ?string $name = 'command-name';
        };
    }

    public function testCanAcquireMutex(): void
    {
        $this->assertNotNull($this->mutex->acquire($this->command));
    }

    public function testShortCommandDeadlineExpiresInsteadOfCreatingAPermanentLock(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::now()->startOfSecond());
        $command = new class extends Command {
            protected ?string $name = 'short';

            public function isolationLockExpiresAt(): DateTimeImmutable
            {
                return CarbonImmutable::now()->addMilliseconds(100);
            }
        };

        $this->assertNotNull($this->mutex->acquire($command));
        $this->travel(1)->second();
        $this->assertFalse($this->mutex->exists($command));
    }

    public function testCommandCannotDisableExpiryWithAZeroInterval(): void
    {
        $command = new class extends Command {
            public function isolationLockExpiresAt(): DateInterval
            {
                return new DateInterval('PT0S');
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->mutex->acquire($command);
    }

    public function testCommandCannotDisableExpiryWithZeroSeconds(): void
    {
        $command = new class extends Command {
            public function isolationLockExpiresAt(): int
            {
                return 0;
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->mutex->acquire($command);
    }

    public function testCannotAcquireHeldMutex(): void
    {
        $this->mutex->acquire($this->command);
        $this->assertNull($this->mutex->acquire($this->command));
    }

    public function testExistsProbesLockWithoutTakingOwnership(): void
    {
        $this->assertFalse($this->mutex->exists($this->command));
        $this->assertNotNull($this->mutex->acquire($this->command));
        $this->assertTrue($this->mutex->exists($this->command));
        $this->assertNull($this->mutex->acquire($this->command));
    }

    public function testCanForceReleaseMutex(): void
    {
        $this->assertNotNull($this->mutex->acquire($this->command));
        $this->mutex->forceRelease($this->command);
        $this->assertFalse($this->mutex->exists($this->command));
    }

    public function testCommandMutexNameWithoutIsolatedMutexNameMethod(): void
    {
        $this->mutex->acquire($this->command);

        $this->assertTrue($this->cache->coordinationStore()->lock('framework' . DIRECTORY_SEPARATOR . 'command-command-name')->isLocked());
    }

    public function testCommandMutexNameWithIsolatedMutexNameMethod(): void
    {
        $command = new class extends Command {
            protected ?string $name = 'command-name';

            /**
             * Get the command's isolation identifier.
             */
            public function isolatableId(): string
            {
                return 'isolated';
            }
        };

        $this->mutex->acquire($command);

        $this->assertTrue($this->cache->coordinationStore()->lock('framework' . DIRECTORY_SEPARATOR . 'command-command-name-isolated')->isLocked());
    }
}
