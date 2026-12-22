<?php

declare(strict_types=1);

namespace Hypervel\Tests\OpenTelemetry\Exporters;

use BadMethodCallException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\OpenTelemetry\Exporters\ConsoleExporterFactory;
use Hypervel\OpenTelemetry\Exporters\ConsoleTransport;
use Hypervel\Tests\TestCase;
use OpenTelemetry\SDK\Logs\Exporter\ConsoleExporter;
use OpenTelemetry\SDK\Metrics\MetricExporter\ConsoleMetricExporter;
use OpenTelemetry\SDK\Trace\SpanExporter\ConsoleSpanExporter;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function get_error_handler;
use function Hypervel\Coroutine\parallel;
use function restore_error_handler;
use function rewind;
use function set_error_handler;
use function stream_get_contents;
use function tmpfile;
use function trigger_error;

class ConsoleExporterFactoryTest extends TestCase
{
    public function testCreatesTheSdkConsoleExporterForEverySignal(): void
    {
        $factory = new ConsoleExporterFactory;

        $this->assertInstanceOf(ConsoleSpanExporter::class, $factory->spanExporter([]));
        $this->assertInstanceOf(ConsoleMetricExporter::class, $factory->metricExporter([]));
        $this->assertInstanceOf(ConsoleExporter::class, $factory->logExporter([]));
    }

    public function testConsoleWritesLeaveSiblingWarningsWithTheirHandler(): void
    {
        $factory = new ConsoleExporterFactory;
        $exporter = $factory->logExporter([]);
        $transport = (new ReflectionProperty($exporter, 'transport'))->getValue($exporter);
        $stream = tmpfile();
        (new ReflectionProperty($transport, 'stream'))->setValue($transport, $stream);

        $warnings = [];
        $previous = set_error_handler(static function (int $level, string $message) use (&$warnings): void {
            $warnings[] = $message;
        });

        try {
            $this->assertTrue($factory->spanExporter([])->shutdown());
            parallel([
                static fn () => $transport->send('record')->await(),
                static fn (): bool => trigger_error('sibling', E_USER_WARNING),
            ]);
            trigger_error('after', E_USER_WARNING);
            $this->assertSame(['sibling', 'after'], $warnings);
            $this->assertTrue($transport->shutdown());
            rewind($stream);
            $this->assertSame('record', stream_get_contents($stream));
        } finally {
            restore_error_handler();
            fclose($stream);
        }

        $this->assertSame($previous, get_error_handler());
        $this->assertFalse($transport->forceFlush());
        $this->expectException(BadMethodCallException::class);
        $transport->send('closed')->await();
    }

    public function testConsoleWritePropagatesCancellationBeforeReturningAFuture(): void
    {
        $transport = new ConsoleTransport;
        (new ReflectionProperty($transport, 'stream'))->setValue($transport, tmpfile());
        $canceled = false;
        $writer = Coroutine::create(static function () use ($transport, &$canceled): void {
            try {
                $transport->send('record');
            } catch (CanceledException) {
                $canceled = true;
            }
        });

        try {
            $this->assertTrue(EngineCoroutine::cancelById($writer, throwException: true));
        } finally {
            $this->assertTrue(Coroutine::joinUninterruptibly([$writer], 2));
        }

        $this->assertTrue($canceled);
    }

    public function testWriteFailureIsReportedWhenAwaitingTheResult(): void
    {
        $transport = new ConsoleTransport;
        (new ReflectionProperty($transport, 'stream'))->setValue($transport, fopen(__FILE__, 'rb'));
        $result = $transport->send('record');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('wrote 0 of 6 bytes');
        $result->await();
    }
}
