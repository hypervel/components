<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use BadMethodCallException;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\CacheManager;
use Hypervel\Cache\Console\ClearCommand;
use Hypervel\Cache\Events\CacheLocksFlushed;
use Hypervel\Cache\Repository;
use Hypervel\Contracts\Cache\CanFlushLocks;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Application;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class ClearCommandTest extends TestCase
{
    use VerifiesDoubles;

    private ClearCommand $command;

    private CacheManager&DoubleInterface $cacheManager;

    private Repository $cacheRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheManager = Double::for(CacheManager::class)->strict();
        $this->cacheRepository = new Repository(new ArrayStore);
        $this->command = new ClearCommand($this->cacheManager);
        $this->command->setHypervel(new Application);
    }

    public function testClearWithNoStoreArgument(): void
    {
        $this->cacheRepository->put('foo', 'bar', ttl: null);
        $this->cacheManager->expects('store')->with(null)->returns($this->cacheRepository);

        $this->assertSame(SymfonyCommand::SUCCESS, $this->runCommand($this->command));

        $this->assertNull($this->cacheRepository->get('foo'));
    }

    public function testClearWillFailWhenFlushFails(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('flush')->returns(false);
        $this->cacheManager->expects('store')->with(null)->returns(new Repository($store));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('rejected flush()');
        $this->runCommand($this->command);
    }

    #[DataProvider('prohibitedOptions')]
    public function testProhibitedCommandDoesNotClearCacheOrLocks(array $options): void
    {
        ClearCommand::prohibit();
        $this->cacheManager->expects('store')->never();

        $this->assertSame(SymfonyCommand::FAILURE, $this->runCommand($this->command, $options));
    }

    /**
     * Provide the cache clearing modes.
     */
    public static function prohibitedOptions(): array
    {
        return [[[]], [['--locks' => true]]];
    }

    public function testClearWithStoreArgument(): void
    {
        $this->cacheRepository->put('foo', 'bar', ttl: null);
        $this->cacheManager->expects('store')->with('foo')->returns($this->cacheRepository);

        $this->runCommand($this->command, ['store' => 'foo']);

        $this->assertNull($this->cacheRepository->get('foo'));
    }

    public function testClearWithInvalidStoreArgument(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->cacheManager->expects('store')->with('bar')->throws(new InvalidArgumentException);

        $this->runCommand($this->command, ['store' => 'bar']);
    }

    #[TestWith(['foo,bar', ['foo', 'bar']])]
    #[TestWith(['0', ['0']])]
    public function testClearWithTagsOption(string $option, array $tags): void
    {
        $this->cacheRepository->tags($tags)->put('tagged', 'value', ttl: null);
        $this->cacheRepository->put('untagged', 'value', ttl: null);
        $this->cacheManager->expects('store')->with(null)->returns($this->cacheRepository);

        $this->runCommand($this->command, ['--tags' => $option]);

        $this->assertNull($this->cacheRepository->tags($tags)->get('tagged'));
        $this->assertSame('value', $this->cacheRepository->get('untagged'));
    }

    public function testClearWithStoreArgumentAndTagsOption(): void
    {
        $this->cacheRepository->tags(['foo'])->put('tagged', 'value', ttl: null);
        $this->cacheRepository->put('untagged', 'value', ttl: null);
        $this->cacheManager->expects('store')->with('redis')->returns($this->cacheRepository);

        $this->runCommand($this->command, ['store' => 'redis', '--tags' => 'foo']);

        $this->assertNull($this->cacheRepository->tags(['foo'])->get('tagged'));
        $this->assertSame('value', $this->cacheRepository->get('untagged'));
    }

    public function testClearLocksWithNoStoreArgument(): void
    {
        $store = $this->lockFlushingStore();
        $store->expects('flushLocks')->returns(true);
        $store->expects('flush')->never();
        $this->cacheManager->expects('store')->with(null)->returns(new Repository($store));

        $this->assertSame(0, $this->runCommand($this->command, ['--locks' => true]));
    }

    public function testClearLocksWithStoreArgument(): void
    {
        $store = $this->lockFlushingStore();
        $store->expects('flushLocks')->returns(true);
        $store->expects('flush')->never();
        $this->cacheManager->expects('store')->with('redis')->returns(new Repository($store));

        $this->assertSame(0, $this->runCommand($this->command, ['store' => 'redis', '--locks' => true]));
    }

    #[TestWith(['--tags'])]
    #[TestWith(['--tags='])]
    #[TestWith(['--tags=foo,,bar'])]
    #[TestWith(['--tags=foo', '--locks'])]
    #[TestWith(['--tags', '--locks'])]
    public function testInvalidTagSelectionFailsBeforeResolvingTheStore(string ...$options): void
    {
        $this->cacheManager->expects('store')->never();

        $input = new ArgvInput(['artisan', ...$options]);
        $this->assertSame(SymfonyCommand::FAILURE, $this->command->run($input, new NullOutput));
    }

    public function testClearLocksWillFailWhenNotSupportedByStore(): void
    {
        $store = Double::for(Store::class)->strict();
        $store->expects('flush')->never();
        $this->cacheManager->expects('store')->with(null)->returns(new Repository($store));

        $this->assertSame(1, $this->runCommand($this->command, ['--locks' => true]));
    }

    public function testClearLocksPropagatesListenerErrorsAfterFlushing(): void
    {
        $events = new Dispatcher;
        $events->listen(CacheLocksFlushed::class, static fn () => throw new BadMethodCallException('Listener failed.'));
        $this->cacheRepository->setEventDispatcher($events);
        $this->cacheManager->expects('store')->with(null)->returns($this->cacheRepository);

        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessageIs('Listener failed.');
        $this->runCommand($this->command, ['--locks' => true]);
    }

    public function testClearLocksWillFailWhenFlushLocksFails(): void
    {
        $store = $this->lockFlushingStore();
        $store->expects('flushLocks')->returns(false);
        $store->expects('flush')->never();
        $this->cacheManager->expects('store')->with(null)->returns(new Repository($store));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('rejected flushLocks()');
        $this->runCommand($this->command, ['--locks' => true]);
    }

    /**
     * Create a store that supports clearing locks.
     */
    protected function lockFlushingStore(): Store&CanFlushLocks&DoubleInterface
    {
        $store = Double::for(Store::class, CanFlushLocks::class)->strict();
        $store->allows('supportsFlushingLocks')->returns(true);

        return $store;
    }

    /**
     * Run the cache clear command with the given input.
     */
    protected function runCommand(SymfonyCommand $command, array $input = []): int
    {
        return $command->run(new ArrayInput($input), new NullOutput);
    }
}
