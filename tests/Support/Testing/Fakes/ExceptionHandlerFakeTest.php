<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support\Testing\Fakes;

use Exception;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Lottery;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\ExpectationFailedException;
use Psr\Log\LogLevel;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

class ExceptionHandlerFakeTest extends TestCase
{
    public function testFakeReturnsExceptionHandlerFake(): void
    {
        $fake = Exceptions::fake();

        $this->assertInstanceOf(ExceptionHandlerFake::class, $fake);
        $this->assertInstanceOf(ExceptionHandlerFake::class, Exceptions::getFacadeRoot());
        $this->assertInstanceOf(Handler::class, $fake->handler());
    }

    public function testFakeCalledTwiceReturnsNewFakeWithOriginalHandler(): void
    {
        $fake1 = Exceptions::fake();
        $fake2 = Exceptions::fake();

        $this->assertNotSame($fake1, $fake2);
        $this->assertInstanceOf(Handler::class, $fake2->handler());
    }

    public function testAssertReportedWithClassString(): void
    {
        Exceptions::fake();

        Exceptions::report(new RuntimeException('test'));

        Exceptions::assertReported(RuntimeException::class);
    }

    public function testAssertReportedWithClosure(): void
    {
        Exceptions::fake();

        Exceptions::report(new RuntimeException('test message'));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'test message');
    }

    public function testAssertReportedFailsWhenExceptionNotReported(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIsOrContains('The expected [InvalidArgumentException] exception was not reported.');

        Exceptions::fake();

        Exceptions::report(new RuntimeException('test'));

        Exceptions::assertReported(InvalidArgumentException::class);
    }

    public function testAssertReportedWithClosureFailsWhenNoMatch(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIsOrContains('The expected [RuntimeException] exception was not reported.');

        Exceptions::fake();

        Exceptions::report(new RuntimeException('wrong message'));

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'right message');
    }

    public function testAssertReportedCount(): void
    {
        Exceptions::fake();

        Exceptions::report(new RuntimeException('test 1'));
        Exceptions::report(new RuntimeException('test 2'));

        Exceptions::assertReportedCount(2);
    }

    public function testAssertReportedCountFails(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIsOrContains('The total number of exceptions reported was 2 instead of 1.');

        Exceptions::fake();

        Exceptions::report(new RuntimeException('test 1'));
        Exceptions::report(new RuntimeException('test 2'));

        Exceptions::assertReportedCount(1);
    }

    public function testAssertNotReported(): void
    {
        Exceptions::fake();

        Exceptions::report(new RuntimeException('test'));

        Exceptions::assertNotReported(InvalidArgumentException::class);
    }

    public function testAssertNotReportedFails(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIs('The expected [RuntimeException] exception was reported.');

        Exceptions::fake();

        Exceptions::report(new RuntimeException('test'));

        Exceptions::assertNotReported(RuntimeException::class);
    }

    public function testAssertNotReportedWithClosureFails(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIs('The expected [Throwable] exception was reported.');

        Exceptions::fake();

        Exceptions::report(new RuntimeException('test message'));

        Exceptions::assertNotReported(fn (Throwable $e) => $e->getMessage() === 'test message');
    }

    public function testAssertNotReportedPropagatesAssertionFailuresFromTheCallback(): void
    {
        Exceptions::fake();
        Exceptions::report(new RuntimeException);

        $failure = new ExpectationFailedException('Callback failed');
        $this->expectExceptionObject($failure);

        Exceptions::assertNotReported(fn (RuntimeException $exception): bool => throw $failure);
    }

    public function testAssertNothingReported(): void
    {
        Exceptions::fake();

        Exceptions::assertNothingReported();
    }

    public function testAssertNothingReportedFails(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIsOrContains('The following exceptions were reported: RuntimeException, InvalidArgumentException.');

        Exceptions::fake();

        Exceptions::report(new RuntimeException('test 1'));
        Exceptions::report(new InvalidArgumentException('test 2'));

        Exceptions::assertNothingReported();
    }

    public function testReportedReturnsAllReportedExceptions(): void
    {
        Exceptions::fake();

        $exception1 = new RuntimeException('test 1');
        $exception2 = new InvalidArgumentException('test 2');

        Exceptions::report($exception1);
        Exceptions::report($exception2);

        $reported = Exceptions::reported();

        $this->assertCount(2, $reported);
        $this->assertSame($exception1, $reported[0]);
        $this->assertSame($exception2, $reported[1]);
    }

    public function testFakeWithSpecificExceptionsOnlyFakesThose(): void
    {
        Exceptions::fake([RuntimeException::class]);

        Exceptions::report(new RuntimeException('test 1'));
        Exceptions::report(new RuntimeException('test 2'));

        Exceptions::assertReported(RuntimeException::class);
        Exceptions::assertReportedCount(2);
        Exceptions::assertNotReported(InvalidArgumentException::class);
    }

    public function testFakeSelectsAndRecordsTheMappedExceptionOnce(): void
    {
        $failure = new InvalidArgumentException;
        $mapped = new UnexpectedValueException('mapped', previous: $failure);
        $calls = 0;
        Exceptions::map(static function (InvalidArgumentException $exception) use (&$calls, $mapped): Throwable {
            ++$calls;

            return $mapped;
        });
        $fake = Exceptions::fake([RuntimeException::class]);

        $fake->report($failure);
        $fake->report($failure);
        $fake->report($mapped);

        $this->assertSame(1, $calls);
        $fake->assertReportedCount(1);
        $fake->assertReported(static fn (RuntimeException|InvalidArgumentException $exception): bool => $exception === $mapped);
        $fake->assertReported(Throwable::class);
    }

    public function testFakeHonorsMappedExclusionsAndThrottling(): void
    {
        Exceptions::map(static fn (InvalidArgumentException $exception): Throwable => $exception->getPrevious() ?? new RuntimeException);
        Exceptions::dontReport(RuntimeException::class);
        Exceptions::throttleUsing(static fn (Throwable $exception): Lottery => Lottery::odds(0, 1));
        $fake = Exceptions::fake();
        $ignored = new InvalidArgumentException;
        $sampled = new Exception;

        $this->assertFalse($fake->shouldReport($ignored));
        $this->assertTrue($fake->shouldReport($sampled));
        $fake->report($ignored);
        $fake->report($sampled);

        $this->assertFalse($fake->shouldReport($sampled));
        $this->assertFalse($fake->shouldReport(new InvalidArgumentException(previous: $sampled)));
        $fake->assertNothingReported();
    }

    public function testThrowOnReport(): void
    {
        Exceptions::fake()->throwOnReport();
        $failure = new RuntimeException('test exception');

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                Exceptions::report($failure);
                $this->fail('The fake did not throw.');
            } catch (RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }
        }

        Exceptions::assertReportedCount(1);
        Exceptions::fake();
        Exceptions::report($failure);
        Exceptions::assertReportedCount(1);
    }

    public function testRejectedReportsStayRejected(): void
    {
        $checks = 0;
        Exceptions::dontReportWhen(static function () use (&$checks): bool {
            return ++$checks === 1;
        });
        $fake = Exceptions::fake()->throwOnReport();
        $exception = new RuntimeException;

        $fake->report($exception);
        $fake->report($exception);

        $this->assertFalse($fake->shouldReport($exception));
        $this->assertSame(1, $checks);
        $fake->assertNothingReported();
    }

    public function testUnfakedReportsForwardContextAndLevel(): void
    {
        $exception = new InvalidArgumentException('test');
        $handler = $this->createPartialMock(Handler::class, ['shouldReport', 'report']);
        $handler->expects($this->once())->method('shouldReport')->with($exception)->willReturn(false);
        $handler->expects($this->once())->method('report')->with($exception, ['id' => 1], LogLevel::WARNING);

        Exceptions::fake([RuntimeException::class])->setHandler($handler);

        $this->assertFalse(Exceptions::shouldReport($exception));
        Exceptions::report($exception, ['id' => 1], LogLevel::WARNING);

        Exceptions::assertNothingReported();
    }

    public function testThrowFirstReported(): void
    {
        Exceptions::fake();

        Exceptions::report(new RuntimeException('first'));
        Exceptions::report(new InvalidArgumentException('second'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('first');

        Exceptions::throwFirstReported();
    }

    public function testThrowFirstReportedDoesNothingWhenEmpty(): void
    {
        Exceptions::fake();

        Exceptions::throwFirstReported();

        Exceptions::assertNothingReported();
    }

    public function testSetHandler(): void
    {
        $fake = Exceptions::fake();
        $newHandler = $this->createStub(ExceptionHandler::class);

        $result = $fake->setHandler($newHandler);

        $this->assertSame($fake, $result);
        $this->assertSame($newHandler, $fake->handler());
    }

    public function testReportingStateAndContextComeFromTheHandler(): void
    {
        $exception = new RuntimeException('Test exception');
        $handler = $this->createMock(ExceptionHandler::class);
        $handler->expects($this->once())->method('isReporting')->with($exception)->willReturn(true);
        $handler->expects($this->once())->method('contextForException')->with($exception)->willReturn(['key' => 'value', 'exception' => $exception]);
        $handler->expects($this->once())->method('buildContextForException')->with($exception)->willReturn(['key' => 'value']);

        $fake = Exceptions::fake()->setHandler($handler);

        $this->assertTrue($fake->isReporting($exception));
        $this->assertSame(['key' => 'value', 'exception' => $exception], $fake->contextForException($exception));
        $this->assertSame(['key' => 'value'], $fake->buildContextForException($exception));
    }
}
