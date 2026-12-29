<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use BadMethodCallException;
use DateInterval;
use DateTimeImmutable;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackStore;
use Hypervel\Console\CacheCommandMutex;
use Hypervel\Console\Command;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Console\Fixtures\FakeCacheFactory;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class CacheCommandMutexTest extends TestCase
{
    use VerifiesDoubles;

    protected CacheCommandMutex $mutex;

    protected Command $command;

    protected FakeCacheFactory $cacheFactory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheFactory = new FakeCacheFactory(new Repository(new ArrayStore));
        $this->mutex = new CacheCommandMutex($this->cacheFactory);
        $this->command = new class extends Command {
            protected ?string $name = 'command-name';
        };
    }

    public function testRejectsAStoreWithoutLocks(): void
    {
        $this->cacheFactory->repository = new Repository(Double::for(Store::class)->strict());

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('does not support locks');
        $this->mutex->acquire($this->command);
    }

    public function testRejectsACompositeStoreWithoutLocks(): void
    {
        $this->cacheFactory->repository = new Repository(new StackStore([Double::for(Store::class)->strict()]));

        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('does not support locks');
        $this->mutex->acquire($this->command);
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

    public function testCanAcquireMutexWithCustomConnection(): void
    {
        $this->mutex->useStore('test');

        $this->assertNotNull($this->mutex->acquire($this->command));
        $this->assertSame('test', $this->cacheFactory->name);
        $this->assertNull($this->mutex->acquire($this->command));
    }

    public function testCommandMutexNameWithoutIsolatedMutexNameMethod(): void
    {
        $this->mutex->acquire($this->command);

        $this->assertTrue($this->cacheFactory->repository->lock('framework' . DIRECTORY_SEPARATOR . 'command-command-name')->isLocked());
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

        $this->assertTrue($this->cacheFactory->repository->lock('framework' . DIRECTORY_SEPARATOR . 'command-command-name-isolated')->isLocked());
    }
}
