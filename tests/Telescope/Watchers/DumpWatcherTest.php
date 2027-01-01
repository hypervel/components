<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\DumpWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use ReflectionProperty;
use Symfony\Component\VarDumper\VarDumper;

#[WithConfig('telescope.watchers', [
    DumpWatcher::class => true,
])]
class DumpWatcherTest extends FeatureTestCase
{
    public function testActiveDumpWatcherRecordsEntryAndLabel(): void
    {
        $delegated = [];
        $this->installWatcher(
            function (mixed $value, ?string $label = null) use (&$delegated): void {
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

    public function testPausedRecordingDelegatesWithLabel(): void
    {
        Telescope::stopRecording();
        $delegated = [];
        $this->installWatcher(
            function (mixed $value, ?string $label = null) use (&$delegated): void {
                $delegated[] = [$value, $label];
            },
        );

        VarDumper::dump('not-recording', 'not-recording-label');

        $this->assertSame([['not-recording', 'not-recording-label']], $delegated);
        $this->assertSame([], Telescope::getEntriesQueue());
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
            static function (): void {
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
            static function (): void {
            },
        );
        $firstHandler = $this->varDumperHandler();

        DumpWatcher::flushState();

        $this->assertNull($this->varDumperHandler());
        $this->assertFalse($this->watcherInstalled());

        $this->installWatcher(
            static function (): void {
            },
        );

        $this->assertNotSame($firstHandler, $this->varDumperHandler());
        $this->assertTrue($this->watcherInstalled());
    }

    /**
     * Install a fresh dump watcher around the given owner.
     */
    protected function installWatcher(callable $previous): DumpWatcher
    {
        DumpWatcher::flushState();
        VarDumper::setHandler($previous);

        $watcher = $this->app->makeTransient(DumpWatcher::class);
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
