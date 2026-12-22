<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Log;

use Exception;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Log\Formatters\JsonFormatter;
use Hypervel\Log\Logger;
use Hypervel\Support\Facades\Log;
use Hypervel\Testbench\TestCase;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Override;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function json_decode;

final class JsonFormatterTest extends TestCase
{
    /**
     * Configure the test environment.
     */
    #[Override]
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('logging.default', 'testing');
        $app->make('config')->set('logging.channels', [
            'testing' => [
                'driver' => 'monolog',
                'handler' => TestHandler::class,
                'formatter' => JsonFormatter::class,
            ],
        ]);
    }

    public function testExceptionContextIsEnrichedOnDirectLogging(): void
    {
        Log::error('fail', ['exception' => new ContextProvidingException('Something went wrong')]);

        $formatted = $this->getFormattedJson();

        $exceptionData = $formatted['context']['exception'];
        $this->assertSame('bar', $exceptionData['foo']);
        $this->assertSame('numeric', $exceptionData[123] ?? null);
        $this->assertSame(ContextProvidingException::class, $exceptionData['class']);
    }

    public function testExceptionContextIsEnrichedOnDirectLoggingWithoutExceptionHandling(): void
    {
        $this->withoutExceptionHandling();

        Log::error('fail', ['exception' => new ContextProvidingException('Something went wrong')]);

        $exceptionData = $this->getFormattedJson()['context']['exception'];
        $this->assertSame('bar', $exceptionData['foo']);
        $this->assertSame('numeric', $exceptionData[123] ?? null);
    }

    public function testExceptionContextIsNotDuplicatedWhenGoingThroughReport(): void
    {
        $exception = new ContextProvidingException('Something went wrong');

        $this->app->make(ExceptionHandlerContract::class)->report($exception, [123 => 'inline', 456 => 'added']);

        $formatted = $this->getFormattedJson();

        // Context should be at the top level (from the handler), with inline numeric keys preserved
        $this->assertSame('bar', $formatted['context']['foo']);
        $this->assertSame('inline', $formatted['context'][123] ?? null);
        $this->assertSame('added', $formatted['context'][456] ?? null);

        // But NOT enriched inside the normalized exception (formatter should skip)
        $exceptionData = $formatted['context']['exception'];
        $this->assertArrayNotHasKey('foo', $exceptionData);
    }

    public function testStackDriverEnrichesBothHandlersOnDirectLogging(): void
    {
        $handlerA = new TestHandler;
        $handlerB = new TestHandler;

        $monolog = new Monolog('test', [$handlerA, $handlerB]);
        foreach ([$handlerA, $handlerB] as $h) {
            $h->setFormatter(new JsonFormatter);
        }

        $exception = new ContextProvidingException('Stack test');

        $monolog->error('fail', ['exception' => $exception]);

        foreach (['handlerA' => $handlerA, 'handlerB' => $handlerB] as $name => $h) {
            $formatted = $this->getFormattedJson($h);
            $exceptionData = $formatted['context']['exception'];

            $this->assertSame('bar', $exceptionData['foo'], "Expected enriched context on {$name}");
            $this->assertSame(ContextProvidingException::class, $exceptionData['class']);
        }
    }

    public function testStackDriverSkipsEnrichmentOnBothHandlersWhenReporting(): void
    {
        $handlerA = new TestHandler;
        $handlerB = new TestHandler;

        $monolog = new Monolog('test', [$handlerA, $handlerB]);
        foreach ([$handlerA, $handlerB] as $h) {
            $h->setFormatter(new JsonFormatter);
        }

        $this->app->instance(LoggerInterface::class, new Logger($monolog));

        $exceptionHandler = new Handler($this->app);
        $this->app->instance(ExceptionHandlerContract::class, $exceptionHandler);

        $exception = new ContextProvidingException('Stack report test');

        $exceptionHandler->report($exception);

        foreach (['handlerA' => $handlerA, 'handlerB' => $handlerB] as $name => $h) {
            $formatted = $this->getFormattedJson($h);

            $this->assertSame('bar', $formatted['context']['foo'], "Context should be at top level on {$name}");

            $exceptionData = $formatted['context']['exception'];
            $this->assertArrayNotHasKey('foo', $exceptionData, "Formatter should not enrich on {$name}");
        }
    }

    public function testPreviousExceptionContextIsAlsoEnriched(): void
    {
        $previous = new ContextProvidingException('Root cause');
        $outer = new RuntimeException('Wrapper', 0, $previous);

        Log::error('fail', ['exception' => $outer]);

        $formatted = $this->getFormattedJson();
        $exceptionData = $formatted['context']['exception'];

        $this->assertSame(RuntimeException::class, $exceptionData['class']);
        $this->assertArrayHasKey('previous', $exceptionData);

        $previousData = $exceptionData['previous'];
        $this->assertSame(ContextProvidingException::class, $previousData['class']);
        $this->assertSame('bar', $previousData['foo']);
    }

    public function testReportEnrichesPreviousExceptionContext(): void
    {
        $exception = new RuntimeException('Wrapper', 0, new ContextProvidingException('Root cause'));

        $this->app->make(ExceptionHandlerContract::class)->report($exception);

        $formatted = $this->getFormattedJson();

        // The outer exception has no context() method, so nothing at the top level
        $this->assertArrayNotHasKey('foo', $formatted['context']);

        $exceptionData = $formatted['context']['exception'];

        // Outer exception should NOT be enriched (isReporting matches it)
        $this->assertArrayNotHasKey('foo', $exceptionData);

        // Previous exception SHOULD be enriched (isReporting does not match it)
        $this->assertArrayHasKey('previous', $exceptionData);
        $previousData = $exceptionData['previous'];
        $this->assertSame(ContextProvidingException::class, $previousData['class']);
        $this->assertSame('bar', $previousData['foo']);
    }

    public function testExceptionWithoutContextMethodIsNotEnriched(): void
    {
        Log::error('fail', ['exception' => new RuntimeException('Plain exception')]);

        $formatted = $this->getFormattedJson();
        $exceptionData = $formatted['context']['exception'];

        $this->assertSame(RuntimeException::class, $exceptionData['class']);
        $this->assertSame('Plain exception', $exceptionData['message']);
        $this->assertArrayNotHasKey('foo', $exceptionData);
    }

    public function testContextCallbacksAreIncludedInFormatterEnrichment(): void
    {
        $this->app->make(ExceptionHandlerContract::class)->buildContextUsing(function (Throwable $e): array {
            return ['callback_key' => 'callback_value', '123' => 'updated', '456' => 'added'];
        });

        $exception = new ContextProvidingException('With callbacks');

        Log::error('fail', ['exception' => $exception]);

        $formatted = $this->getFormattedJson();
        $exceptionData = $formatted['context']['exception'];

        $this->assertSame('bar', $exceptionData['foo']);
        $this->assertSame('callback_value', $exceptionData['callback_key']);
        $this->assertSame('updated', $exceptionData[123] ?? null);
        $this->assertSame('added', $exceptionData[456] ?? null);
    }

    public function testContextCallbacksLoggingTheReportedExceptionRunOncePerReport(): void
    {
        $calls = 0;

        $this->app->make(ExceptionHandlerContract::class)->buildContextUsing(function (Throwable $e) use (&$calls): array {
            // Stop runaway re-entry so a regression fails the count instead of recursing indefinitely.
            if (++$calls > 3) {
                return [];
            }

            Log::error('context callback', ['exception' => $e]);

            return ['callback_key' => 'callback_value'];
        });

        $this->app->make(ExceptionHandlerContract::class)->report(new ContextProvidingException('Logged while building context'));

        $this->assertSame(1, $calls);
    }

    public function testNonScalarContextValuesAreNormalized(): void
    {
        $exception = new ObjectContextException('Has objects in context');

        Log::error('fail', ['exception' => $exception]);

        $formatted = $this->getFormattedJson();
        $exceptionData = $formatted['context']['exception'];

        $this->assertIsArray($exceptionData['nested']);
        $this->assertSame(ObjectContextException::class, $exceptionData['class']);
    }

    public function testBothOuterAndPreviousContextEnrichedOnDirectLogging(): void
    {
        $previous = new ContextProvidingException('Root cause');
        $outer = new AnotherContextProvidingException('Wrapper', 0, $previous);

        Log::error('fail', ['exception' => $outer]);

        $formatted = $this->getFormattedJson();
        $exceptionData = $formatted['context']['exception'];

        // Outer exception should have its own context
        $this->assertSame('outer_value', $exceptionData['outer_key']);
        $this->assertSame(AnotherContextProvidingException::class, $exceptionData['class']);

        // Previous exception should have its own context
        $this->assertArrayHasKey('previous', $exceptionData);
        $previousData = $exceptionData['previous'];
        $this->assertSame('bar', $previousData['foo']);
        $this->assertSame(ContextProvidingException::class, $previousData['class']);

        // Context keys should not bleed between exceptions
        $this->assertArrayNotHasKey('foo', $exceptionData);
        $this->assertArrayNotHasKey('outer_key', $previousData);
    }

    public function testBothOuterAndPreviousContextOnReport(): void
    {
        $previous = new ContextProvidingException('Root cause');
        $outer = new AnotherContextProvidingException('Wrapper', 0, $previous);

        $this->app->make(ExceptionHandlerContract::class)->report($outer);

        $formatted = $this->getFormattedJson();

        // Outer's context should be at the top level (from the handler)
        $this->assertSame('outer_value', $formatted['context']['outer_key']);

        $exceptionData = $formatted['context']['exception'];

        // Outer should NOT be enriched by the formatter (isReporting matches)
        $this->assertArrayNotHasKey('outer_key', $exceptionData);

        // Previous SHOULD be enriched by the formatter (isReporting does not match)
        $this->assertArrayHasKey('previous', $exceptionData);
        $previousData = $exceptionData['previous'];
        $this->assertSame('bar', $previousData['foo']);
        $this->assertSame(ContextProvidingException::class, $previousData['class']);
    }

    public function testFormatterHandlesNormalizationDepthLimit(): void
    {
        $formatter = new JsonFormatter;
        $formatter->setMaxNormalizeDepth(3);

        $handler = new TestHandler;
        $handler->setFormatter($formatter);
        $monolog = new Monolog('test', [$handler]);

        $inner = new ContextProvidingException('inner');
        $outer = new ContextProvidingException('outer', 0, $inner);

        $monolog->error('fail', ['exception' => $outer]);

        $formatted = $this->getFormattedJson($handler);
        $exceptionData = $formatted['context']['exception'];

        // Outermost exception at depth 2 — context normalize called at depth 3,
        // within limit so the array is returned (values inside may be depth-truncated)
        $this->assertArrayHasKey('foo', $exceptionData);

        // The previous exception fits at depth 3, but its context would exceed the limit.
        $this->assertArrayHasKey('previous', $exceptionData);
        $this->assertArrayNotHasKey('foo', $exceptionData['previous']);
        $this->assertSame(0, $inner->calls);
        $this->assertSame(ContextProvidingException::class, $exceptionData['previous']['class']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCancellationInterruptsExceptionContextEnrichment(bool $duringResolution): void
    {
        $failure = new RuntimeException('Cleanup failed.', 0, new CanceledException);
        $resolutionFailure = $duringResolution ? $failure : new Exception('Handler unavailable.');
        $this->app->bind(ExceptionHandlerContract::class, static fn (): never => throw $resolutionFailure);

        $exception = new ContextProvidingException;
        $exception->contextFailure = $duringResolution ? null : $failure;

        try {
            Log::warning('fail', ['exception' => $exception]);
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);

            return;
        }

        $this->fail('Expected cancellation to interrupt formatting.');
    }

    public function testNoHandlerSetMergesExceptionContext(): void
    {
        $this->app->bind(ExceptionHandlerContract::class, function (): never {
            throw new Exception('this never works');
        });
        Log::warning('fail', ['exception' => new ContextProvidingException('Oh no!')]);

        $formatted = $this->getFormattedJson();

        $exceptionData = $formatted['context']['exception'];
        $this->assertSame('bar', $exceptionData['foo']);
        $this->assertSame('numeric', $exceptionData[123] ?? null);
        $this->assertSame(ContextProvidingException::class, $exceptionData['class']);
    }

    /**
     * Decode the first formatted log record.
     */
    private function getFormattedJson(?TestHandler $handler = null): array
    {
        $handler ??= $this->app->make('log')->driver()->getLogger()->getHandlers()[0];
        $records = $handler->getRecords();
        $this->assertNotEmpty($records, 'Expected at least one log record');

        $formatted = $records[0]['formatted'];

        return json_decode($formatted, true, 512, JSON_THROW_ON_ERROR);
    }
}

class ContextProvidingException extends Exception
{
    public int $calls = 0;

    public ?RuntimeException $contextFailure = null;

    /**
     * Get the exception's context.
     */
    public function context(): array
    {
        ++$this->calls;

        if ($this->contextFailure !== null) {
            throw $this->contextFailure;
        }

        return ['foo' => 'bar', '123' => 'numeric'];
    }
}

class AnotherContextProvidingException extends Exception
{
    /**
     * Get the exception's context.
     */
    public function context(): array
    {
        return ['outer_key' => 'outer_value'];
    }
}

class ObjectContextException extends Exception
{
    /**
     * Get the exception's context.
     */
    public function context(): array
    {
        return [
            'nested' => new stdClass,
        ];
    }
}
