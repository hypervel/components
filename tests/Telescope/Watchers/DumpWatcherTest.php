<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Hypervel\Cache\CacheManager;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\DumpWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use JMac\Testing\Double;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\VarDumper\VarDumper;
use Throwable;

#[WithConfig('telescope.watchers', [
    DumpWatcher::class => true,
])]
class DumpWatcherTest extends FeatureTestCase
{
    public function testActiveDumpWatcherRecordsEntryAndLabel(): void
    {
        $delegated = [];
        $this->installWatcher(
            $this->app->make(CacheManager::class),
            previous: function (mixed $value, ?string $label = null) use (&$delegated): void {
                $delegated[] = [$value, $label];
            },
        );

        VarDumper::dump($value = 'Telescopes are better than binoculars', 'recorded-label');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame([], $delegated);
        $this->assertSame(EntryType::DUMP, $entry->type);
        $this->assertStringContainsString($value, $entry->content['dump']);
        $this->assertStringContainsString('recorded-label', $entry->content['dump']);
    }

    public function testInactiveDumpWatcherDelegatesWithLabel(): void
    {
        $this->app->make(CacheManager::class)->coordinationStore()->forget('telescope:dump-watcher');
        $delegated = [];
        $this->installWatcher(
            $this->app->make(CacheManager::class),
            previous: function (mixed $value, ?string $label = null) use (&$delegated): void {
                $delegated[] = [$value, $label];
            },
        );

        VarDumper::dump('delegated-value', 'delegated-label');

        $this->assertSame([['delegated-value', 'delegated-label']], $delegated);
        $this->assertCount(0, $this->loadTelescopeEntries());
    }

    public function testDumpDelegatesWithoutResolvingCacheWhenTelescopeIsNotRecording(): void
    {
        Telescope::stopRecording();
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('coordinationStore')->never();
        $delegated = [];
        $this->installWatcher(
            $cache,
            previous: function (mixed $value, ?string $label = null) use (&$delegated): void {
                $delegated[] = [$value, $label];
            },
        );

        VarDumper::dump('not-recording', 'not-recording-label');

        $this->assertSame([['not-recording', 'not-recording-label']], $delegated);
        $this->assertSame([], Telescope::getEntriesQueue());
    }

    #[TestWith([false], 'ordinary cache failure')]
    #[TestWith([true], 'wrapped cancellation')]
    public function testCacheFailureDelegatesTheDumpUnlessCanceled(bool $canceled): void
    {
        $failure = new RuntimeException('Cache unavailable.', previous: $canceled ? new CanceledException : null);
        $cache = Double::for(CacheManager::class)->strict();
        $repository = Double::for(CacheRepository::class)->strict();
        $cache->expects('coordinationStore')
            ->returns($repository);
        $repository->expects('get')
            ->with('telescope:dump-watcher')
            ->throws($failure);
        $delegated = [];
        $this->installWatcher(
            $cache,
            previous: function (mixed $value, ?string $label = null) use (&$delegated): void {
                $delegated[] = [$value, $label];
            },
        );

        $caught = null;

        try {
            VarDumper::dump('cache-failure', 'failure-label');
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($canceled ? $failure : null, $caught);
        $this->assertSame($canceled ? [] : [['cache-failure', 'failure-label']], $delegated);
        $this->assertCount(0, $this->loadTelescopeEntries());
    }

    public function testAlwaysOptionRecordsWithoutResolvingCache(): void
    {
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('coordinationStore')->never();
        $delegated = [];
        $this->installWatcher(
            $cache,
            ['always' => true],
            function (mixed $value, ?string $label = null) use (&$delegated): void {
                $delegated[] = [$value, $label];
            },
        );

        VarDumper::dump('always-recorded', 'always-label');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame([], $delegated);
        $this->assertStringContainsString('always-recorded', $entry->content['dump']);
        $this->assertStringContainsString('always-label', $entry->content['dump']);
    }

    public function testExplicitEnvironmentOwnerIsPreserved(): void
    {
        $delegated = [];
        DumpWatcher::flushState();
        VarDumper::setHandler(function (mixed $value, ?string $label = null) use (&$delegated): void {
            $delegated[] = [$value, $label];
        });
        $_SERVER['VAR_DUMPER_FORMAT'] = 'cli';

        try {
            $this->app->makeTransient(DumpWatcher::class)->register($this->app);

            VarDumper::dump('environment-owned', 'environment-label');

            $this->assertSame([['environment-owned', 'environment-label']], $delegated);
        } finally {
            unset($_SERVER['VAR_DUMPER_FORMAT']);
            DumpWatcher::flushState();
        }
    }

    public function testWatcherRefusesToInstallWithoutAnExistingOwner(): void
    {
        DumpWatcher::flushState();

        $this->app->makeTransient(DumpWatcher::class)->register($this->app);

        $this->assertNull($this->varDumperHandler());
        $this->assertFalse($this->watcherInstalled());
    }

    public function testWatcherDoesNotStackHandlers(): void
    {
        $watcher = $this->installWatcher(
            $this->app->make(CacheManager::class),
            previous: static function (): void {
            },
        );
        $handler = $this->varDumperHandler();

        $watcher->register($this->app);

        $this->assertSame($handler, $this->varDumperHandler());

        VarDumper::dump('single-handler');

        $this->assertCount(1, $this->loadTelescopeEntries());
    }

    public function testFlushStateDropsThePriorApplicationHandlerAndAllowsReregistration(): void
    {
        $this->installWatcher(
            $this->app->make(CacheManager::class),
            previous: static function (): void {
            },
        );
        $firstHandler = $this->varDumperHandler();

        DumpWatcher::flushState();

        $this->assertNull($this->varDumperHandler());
        $this->assertFalse($this->watcherInstalled());

        $this->installWatcher(
            $this->app->make(CacheManager::class),
            previous: static function (): void {
            },
        );

        $this->assertNotSame($firstHandler, $this->varDumperHandler());
        $this->assertTrue($this->watcherInstalled());
    }

    /**
     * Install a fresh dump watcher around the given owner.
     */
    protected function installWatcher(
        CacheManager $cache,
        array $options = [],
        ?callable $previous = null,
    ): DumpWatcher {
        DumpWatcher::flushState();
        VarDumper::setHandler($previous);

        $watcher = $this->app->make(DumpWatcher::class, ['cache' => $cache, 'options' => $options]);
        $watcher->register($this->app);

        return $watcher;
    }

    /**
     * Get the current Symfony dump handler.
     */
    protected function varDumperHandler(): mixed
    {
        return (new ReflectionProperty(VarDumper::class, 'handler'))->getValue();
    }

    /**
     * Determine if Telescope owns the current dump handler.
     */
    protected function watcherInstalled(): bool
    {
        return (new ReflectionProperty(DumpWatcher::class, 'installed'))->getValue();
    }
}
