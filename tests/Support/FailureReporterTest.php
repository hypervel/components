<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Container\Container;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Support\FailureReporter;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function file_get_contents;
use function ini_set;
use function mkdir;

class FailureReporterTest extends TestCase
{
    use VerifiesDoubles;

    protected bool $runTestsInCoroutine = false;

    protected string $tempDir;

    protected string $errorLog;

    protected string|false|null $previousErrorLog = null;

    protected string|false|null $previousLogErrors = null;

    /**
     * Create the temporary error log directory.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = ParallelTesting::tempDir('FailureReporterTest');
        (new Filesystem)->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);
        $this->errorLog = $this->tempDir . '/php-error.log';
    }

    /**
     * Restore error logging and remove temporary files.
     */
    protected function tearDown(): void
    {
        if ($this->previousErrorLog !== null && $this->previousErrorLog !== false) {
            ini_set('error_log', $this->previousErrorLog);
        }

        if ($this->previousLogErrors !== null && $this->previousLogErrors !== false) {
            ini_set('log_errors', $this->previousLogErrors);
        }

        (new Filesystem)->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testReportsThroughTheBoundExceptionHandler(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $exception = new RuntimeException('reported through handler');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($exception));
        $container->instance(ExceptionHandler::class, $handler);

        FailureReporter::report($exception);

        $this->assertFileDoesNotExist($this->errorLog);
    }

    public function testShutdownLogsEveryCleanupFailureWithoutCallingTheApplicationHandler(): void
    {
        $this->bindReportingHandler()->expects('report')->never();
        $this->routeErrorsToTempFile();
        $first = new stdClass;
        $second = new stdClass;
        CoroutineCleanup::register($first, static fn () => throw new RuntimeException('First disconnect failed'));
        CoroutineCleanup::register($second, static fn () => throw new RuntimeException('Second disconnect failed'));

        CoroutineCleanup::flushState();

        $log = $this->errorLogContents();
        $this->assertStringContainsString('First disconnect failed', $log);
        $this->assertStringContainsString('Second disconnect failed', $log);
    }

    public function testFallsBackToThePhpErrorLogWithoutAHandler(): void
    {
        Container::setInstance(new Container);
        $this->routeErrorsToTempFile();

        FailureReporter::report(new RuntimeException('fallback without handler'));
        FailureReporter::reportUnlessCanceled(new RuntimeException('operation without handler'));

        $contents = $this->errorLogContents();
        $this->assertStringContainsString('fallback without handler', $contents);
        $this->assertStringContainsString('operation without handler', $contents);
        $this->assertStringNotContainsString(BindingResolutionException::class, $contents);
    }

    public function testHandlerFailureFallsBackWithoutPropagating(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $exception = new RuntimeException('original cleanup failure');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($exception))->throws(new RuntimeException('handler failed'));
        $container->instance(ExceptionHandler::class, $handler);
        $this->routeErrorsToTempFile();

        FailureReporter::report($exception);

        $contents = $this->errorLogContents();
        $this->assertStringContainsString('original cleanup failure', $contents);
        $this->assertStringNotContainsString('handler failed', $contents);
    }

    public function testReportUnlessCanceledLogsBothFailuresWhenReportingFails(): void
    {
        $exception = new RuntimeException('Listener failed.');
        $this->bindReportingHandler()->expects('report')->with(Argument::same($exception))->throws(new RuntimeException('Reporter failed.'));
        $this->routeErrorsToTempFile();

        FailureReporter::reportUnlessCanceled($exception);

        $contents = $this->errorLogContents();
        $this->assertStringContainsString('Listener failed.', $contents);
        $this->assertStringContainsString('Reporter failed.', $contents);
    }

    #[TestWith([false], 'operation canceled')]
    #[TestWith([true], 'reporting canceled')]
    public function testReportUnlessCanceledPropagatesCancellationThroughCleanup(bool $whileReporting): void
    {
        $cancellation = new RuntimeException('Cleanup failed.', previous: new CanceledException);
        $exception = $whileReporting ? new RuntimeException('Listener failed.') : $cancellation;
        $handler = $this->bindReportingHandler();
        $this->routeErrorsToTempFile();

        if ($whileReporting) {
            $handler->expects('report')->with(Argument::same($exception))->throws($cancellation);
        } else {
            $handler->expects('report')->never();
        }

        try {
            FailureReporter::reportUnlessCanceled($exception);
        } catch (Throwable $caught) {
        }

        $this->assertSame($cancellation, $caught ?? null);
        $this->assertFileDoesNotExist($this->errorLog);
    }

    public function testCancellationIsNotReportedOrLogged(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->never();
        $container->instance(ExceptionHandler::class, $handler);
        $this->routeErrorsToTempFile();

        FailureReporter::report(new CanceledException('cleanup canceled'));

        $this->assertFileDoesNotExist($this->errorLog);
    }

    public function testCancellationFromTheExceptionHandlerIsNotLogged(): void
    {
        $container = new Container;
        Container::setInstance($container);
        $exception = new RuntimeException('original cleanup failure');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($exception))->throws(
            new CanceledException('reporting canceled')
        );
        $container->instance(ExceptionHandler::class, $handler);
        $this->routeErrorsToTempFile();

        FailureReporter::report($exception);

        $this->assertFileDoesNotExist($this->errorLog);
    }

    #[TestWith([false], 'rethrown cleanup failure')]
    #[TestWith([true], 'mapped cleanup failure')]
    public function testCancellationCarryingCleanupFailureStillFallsBackToTheErrorLog(bool $mapped): void
    {
        $cleanupFailure = new RuntimeException('cleanup failure during cancellation', previous: new CanceledException('canceled'));
        $thrown = $mapped
            ? new RuntimeException('mapped cleanup failure', previous: $cleanupFailure)
            : $cleanupFailure;
        $this->bindReportingHandler()->expects('report')->with(Argument::same($cleanupFailure))->throws($thrown);
        $this->routeErrorsToTempFile();

        FailureReporter::report($cleanupFailure);

        $this->assertStringContainsString('cleanup failure during cancellation', $this->errorLogContents());
    }

    public function testPreferCancellationReportsTheFailureDisplacedByCancellation(): void
    {
        $failure = new RuntimeException('displaced failure');
        $cancellation = new CanceledException('canceled');
        $this->bindReportingHandler()->expects('report')->with(Argument::same($failure));

        $this->assertSame($cancellation, FailureReporter::preferCancellation($failure, $cancellation));
    }

    public function testPreferCancellationKeepsTheFirstFailureAndReportsTheLaterOne(): void
    {
        $first = new RuntimeException('first failure');
        $later = new RuntimeException('later failure');
        $this->bindReportingHandler()->expects('report')->with(Argument::same($later));

        $this->assertSame($first, FailureReporter::preferCancellation($first, $later));
    }

    public function testPreferCancellationReportsNothingWithoutADistinctLoser(): void
    {
        $failure = new RuntimeException('failure');
        $this->bindReportingHandler()->expects('report')->never();

        $this->assertSame($failure, FailureReporter::preferCancellation(null, $failure));
        $this->assertSame($failure, FailureReporter::preferCancellation($failure, $failure));
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'wrapped cancellation')]
    public function testPreferCancellationReturnsCancellationRaisedWhileReportingADisplacedFailure(bool $wrapped): void
    {
        $first = new RuntimeException('first failure');
        $later = new RuntimeException('later failure');
        $cancellation = new CanceledException('reporting canceled');
        $reportingFailure = $wrapped
            ? new RuntimeException('reporting wrapper', previous: $cancellation)
            : $cancellation;
        $handler = $this->bindReportingHandler();
        $handler->expects('report')->with(Argument::same($later))->ordered()->throws($reportingFailure);
        $handler->expects('report')->with(Argument::same($first))->ordered();
        $this->routeErrorsToTempFile();

        $this->assertSame($reportingFailure, FailureReporter::preferCancellation($first, $later));
        $this->assertFileDoesNotExist($this->errorLog);
    }

    public function testPreferCancellationKeepsAnExistingCancellationWhenReportingIsCanceled(): void
    {
        $originalCancellation = new CanceledException('original cancellation');
        $later = new RuntimeException('later failure');
        $this->bindReportingHandler()->expects('report')->with(Argument::same($later))->throws(
            new CanceledException('reporting canceled')
        );
        $this->routeErrorsToTempFile();

        $this->assertSame($originalCancellation, FailureReporter::preferCancellation($originalCancellation, $later));
        $this->assertFileDoesNotExist($this->errorLog);
    }

    public function testCaptureKeepsFirstFailureAndReturnsReportingCancellation(): void
    {
        $first = new RuntimeException('first failure');
        $later = new RuntimeException('later failure');
        $reportingCancellation = new CanceledException('reporting canceled');
        $this->bindReportingHandler()->expects('report')->with(Argument::same($later))->throws($reportingCancellation);
        $this->routeErrorsToTempFile();

        $held = null;
        $this->assertNull(FailureReporter::capture($held, $first));
        $this->assertSame($first, $held);
        $this->assertNull(FailureReporter::capture($held, $first));
        $this->assertSame($reportingCancellation, FailureReporter::capture($held, $later));
        $this->assertSame($first, $held);
        $this->assertFileDoesNotExist($this->errorLog);
    }

    /**
     * Bind an isolated exception handler.
     */
    private function bindReportingHandler(): ExceptionHandler&DoubleInterface
    {
        $container = new Container;
        Container::setInstance($container);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $container->instance(ExceptionHandler::class, $handler);

        return $handler;
    }

    /**
     * Read the temporary error log.
     */
    private function errorLogContents(): string
    {
        $contents = file_get_contents($this->errorLog);
        $this->assertIsString($contents);

        return $contents;
    }

    /**
     * Route PHP errors to the temporary log.
     */
    private function routeErrorsToTempFile(): void
    {
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);
        $this->previousLogErrors = ini_set('log_errors', '1');
    }
}
