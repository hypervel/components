<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Container\Container;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Support\ProcessUtils;
use Hypervel\Support\Stringable;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function restore_error_handler;
use function set_error_handler;
use function var_export;

class EventProcessTest extends TestCase
{
    protected string $tempDir;

    protected Application $container;

    /**
     * Set up the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('EventProcessTest');
        (new Filesystem)->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);

        $this->container = new Application($this->tempDir);
        Container::setInstance($this->container);
        $this->container->instance(Filesystem::class, new Filesystem);
    }

    /**
     * Tear down the test environment.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testSystemCommandOutputAndErrorsAreWrittenToTheDestination(): void
    {
        $failureOutput = null;
        $event = $this->event('fwrite(STDOUT, "printed"); fwrite(STDERR, "failed"); exit(3);');
        $event->sendOutputTo($path = $this->tempDir . '/output.log');
        $event->onFailureWithOutput(function (Stringable $output) use (&$failureOutput): void {
            $failureOutput = (string) $output;
        });

        $event->run($this->container);

        $written = file_get_contents($path);

        $this->assertSame(3, $event->exitCode());
        $this->assertStringContainsString('printed', $written);
        $this->assertStringContainsString('failed', $written);
        $this->assertSame($written, $failureOutput);
        $this->assertSame($written, $event->getOutput($this->container));
    }

    #[TestWith([false, 'second'])]
    #[TestWith([true, 'firstsecond'])]
    public function testSystemCommandOutputReplacesOrAppendsToTheDestination(bool $append, string $expected): void
    {
        $path = $this->tempDir . '/output.log';

        foreach (['first', 'second'] as $output) {
            $event = $this->event("echo '{$output}';")->sendOutputTo($path, $append);
            $event->run($this->container);
        }

        $this->assertSame($expected, file_get_contents($path));
        $this->assertSame($append ? null : $expected, $event->getOutput($this->container));
    }

    public function testSystemCommandDoesNotRunWhenTheDestinationCannotBeOpened(): void
    {
        $marker = $this->tempDir . '/ran';
        $event = $this->event('touch(' . var_export($marker, true) . ');')->sendOutputTo($this->tempDir);
        $exception = null;

        // An application's error handler can leave the failed open as a warning.
        set_error_handler(static fn (): bool => true, E_WARNING);

        try {
            $event->run($this->container);
        } catch (RuntimeException $caught) {
            $exception = $caught;
        } finally {
            restore_error_handler();
        }

        $this->assertSame("Unable to write the scheduled event output to [{$this->tempDir}].", $exception?->getMessage());
        $this->assertFileDoesNotExist($marker);
    }

    public function testSystemCommandWithoutADestinationKeepsNoOutput(): void
    {
        $event = $this->event('echo "discarded";');

        $event->run($this->container);

        $this->assertSame(0, $event->exitCode());
        $this->assertNull($event->getOutput($this->container));
    }

    /**
     * Create a system event that runs the given PHP code.
     */
    private function event(string $code): Event
    {
        return new Event(
            new EventMutex(CoordinationCache::make()),
            ProcessUtils::escapeArgument(PHP_BINARY) . ' -r ' . ProcessUtils::escapeArgument($code),
            isSystem: true,
        );
    }
}
