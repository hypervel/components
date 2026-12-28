<?php

declare(strict_types=1);

namespace Hypervel\Tests\Prompts;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Prompts\Output\BufferedConsoleOutput;
use Hypervel\Prompts\Progress;
use Hypervel\Prompts\Prompt;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use WeakReference;

use function file_get_contents;
use function file_put_contents;
use function gc_collect_cycles;
use function getmypid;
use function Hypervel\Coroutine\run;
use function implode;
use function mkdir;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function register_shutdown_function;

class ProgressSignalTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    protected string $temporaryDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryDirectory = ParallelTesting::tempDir('ProgressSignalTest');

        (new Filesystem)->deleteDirectory($this->temporaryDirectory);
        mkdir($this->temporaryDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    public function testRestoresExactSignalHandlerAndAsyncMode(): void
    {
        Prompt::fake();

        foreach ([SIG_IGN, static function (): void {
        }] as $index => $handler) {
            $async = $index === 1;
            pcntl_signal(SIGINT, $handler);
            pcntl_async_signals($async);

            $progress = new Progress('Working', 1);
            $progress->start();
            $progress->finish();

            $this->assertSame($handler, pcntl_signal_get_handler(SIGINT));
            $this->assertSame($async, pcntl_async_signals());
        }
    }

    #[RunInSeparateProcess]
    public function testRepeatedStartRestoresTheApplicationSignalState(): void
    {
        Prompt::fake();
        $previousHandler = static function (): void {
        };
        pcntl_signal(SIGINT, $previousHandler);
        pcntl_async_signals(false);

        $progress = new Progress('Working', 1);
        $progress->start();
        $progress->start();
        $progress->finish();

        $this->assertSame($previousHandler, pcntl_signal_get_handler(SIGINT));
        $this->assertFalse(pcntl_async_signals());
    }

    #[RunInSeparateProcess]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testStartFailureRestoresExactSignalAndTerminalState(bool $canceled): void
    {
        Prompt::fake();
        $originalHandler = pcntl_signal_get_handler(SIGINT);
        $originalAsync = pcntl_async_signals();
        $previousHandler = static function (): void {
        };
        $failure = new RuntimeException('unable to render progress');
        $expected = $failure;
        if ($canceled) {
            $expected = new CanceledException;
            Prompt::terminal()->shouldReceive('restoreTty')->once()->andThrow($expected);
        }
        $output = new class($failure) extends BufferedConsoleOutput {
            /** @var list<string> */
            public array $directWrites = [];

            public function __construct(private RuntimeException $failure)
            {
                parent::__construct(decorated: true);
            }

            public function writeDirectly(string $message): void
            {
                $this->directWrites[] = $message;
            }

            protected function doWrite(string $message, bool $newline): void
            {
                throw $this->failure;
            }
        };

        pcntl_signal(SIGINT, $previousHandler);
        pcntl_async_signals(false);
        Prompt::setOutput($output);

        try {
            $progress = new Progress('Working', 1);

            try {
                $progress->start();

                $this->fail('Expected the initial progress render to fail.');
            } catch (CanceledException|RuntimeException $exception) {
                $this->assertSame($expected, $exception);
            }

            $this->assertSame(["\e[?25l", "\e[?25h"], $output->directWrites);
            $this->assertSame($previousHandler, pcntl_signal_get_handler(SIGINT));
            $this->assertFalse(pcntl_async_signals());
            $this->assertFalse(
                (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue(),
            );
        } finally {
            pcntl_signal(SIGINT, $originalHandler);
            pcntl_async_signals($originalAsync);
        }
    }

    #[RunInSeparateProcess]
    public function testAbandonedManualProgressRestoresSignalAndTerminalState(): void
    {
        Prompt::fake();
        $previousHandler = static function (): void {
        };
        pcntl_signal(SIGINT, $previousHandler);
        pcntl_async_signals(false);

        $progress = new Progress('Working', 1);
        $reference = WeakReference::create($progress);
        $progress->start();

        unset($progress);
        gc_collect_cycles();

        $this->assertNull($reference->get());
        $this->assertSame($previousHandler, pcntl_signal_get_handler(SIGINT));
        $this->assertFalse(pcntl_async_signals());
        $this->assertFalse(
            (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue(),
        );
    }

    #[RunInSeparateProcess]
    public function testSigintSettlesAndExitsWhenCancellationRenderingFails(): void
    {
        $observationPath = $this->temporaryDirectory . '/shutdown-observation';
        $pid = pcntl_fork();

        if ($pid === 0) {
            Prompt::fake();
            $previousHandler = static function (): void {
            };
            $failure = new RuntimeException('unable to render progress cancellation');
            $output = new class($failure) extends BufferedConsoleOutput {
                public bool $failFrames = false;

                public bool $frameWriteAttempted = false;

                public function __construct(private RuntimeException $failure)
                {
                    parent::__construct(decorated: true);
                }

                public function writeDirectly(string $message): void
                {
                }

                protected function doWrite(string $message, bool $newline): void
                {
                    if ($this->failFrames) {
                        $this->frameWriteAttempted = true;

                        throw $this->failure;
                    }

                    parent::doWrite($message, $newline);
                }
            };

            pcntl_signal(SIGINT, $previousHandler);
            pcntl_async_signals(false);
            Prompt::setOutput($output);

            $progress = new Progress('Working', 1);
            $progress->start();
            $output->failFrames = true;
            $continuedAfterSignal = false;

            register_shutdown_function(static function () use (
                &$continuedAfterSignal,
                $observationPath,
                $output,
                $previousHandler,
            ): void {
                file_put_contents($observationPath, implode(':', [
                    (int) (pcntl_signal_get_handler(SIGINT) === $previousHandler),
                    (int) (pcntl_async_signals() === false),
                    (int) (! (new ReflectionProperty(Prompt::class, 'cursorHidden'))->getValue()),
                    (int) $output->frameWriteAttempted,
                    (int) $continuedAfterSignal,
                ]));
            });

            posix_kill(getmypid(), SIGINT);
            $continuedAfterSignal = true;

            exit(1);
        }

        $this->assertGreaterThan(0, $pid);
        $this->assertSame($pid, pcntl_waitpid($pid, $status));
        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertFileExists($observationPath);
        $this->assertSame('1:1:1:1:0', file_get_contents($observationPath));
    }

    #[RunInSeparateProcess]
    public function testCoroutineProgressLeavesProcessSignalStateUntouched(): void
    {
        Prompt::fake();
        $previousHandler = static function (): void {
        };

        pcntl_signal(SIGINT, $previousHandler);
        pcntl_async_signals(false);

        run(function () use ($previousHandler): void {
            $progress = new Progress('Working', 1);
            $progress->start();

            $this->assertSame($previousHandler, pcntl_signal_get_handler(SIGINT));
            $this->assertFalse(pcntl_async_signals());

            $progress->finish();

            $this->assertSame($previousHandler, pcntl_signal_get_handler(SIGINT));
            $this->assertFalse(pcntl_async_signals());
        });

        $this->assertSame($previousHandler, pcntl_signal_get_handler(SIGINT));
        $this->assertFalse(pcntl_async_signals());
    }
}
