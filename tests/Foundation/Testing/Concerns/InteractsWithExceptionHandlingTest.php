<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Foundation\Testing\Concerns\WithoutExceptionHandlingHandler;
use Hypervel\Support\Facades\Exceptions;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Testing\Fakes\ExceptionHandlerFake;
use Hypervel\Testbench\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class InteractsWithExceptionHandlingTest extends TestCase
{
    public function testWithoutExceptionHandlingRethrowsExceptions(): void
    {
        $this->withoutExceptionHandling();

        Route::get('/error', function () {
            throw new RuntimeException('Something went wrong');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Something went wrong');

        $this->get('/error');
    }

    public function testWithoutExceptionHandlingReplacesHandler(): void
    {
        $this->withoutExceptionHandling();

        $handler = $this->app->make(ExceptionHandler::class);

        $this->assertInstanceOf(WithoutExceptionHandlingHandler::class, $handler);
    }

    public function testWithExceptionHandlingRestoresOriginalHandler(): void
    {
        $originalHandler = $this->app->make(ExceptionHandler::class);
        $this->assertSame($originalHandler, Exceptions::getFacadeRoot());

        $this->withoutExceptionHandling();
        $this->assertSame(app(ExceptionHandler::class), Exceptions::getFacadeRoot());
        $this->withExceptionHandling();

        $restoredHandler = $this->app->make(ExceptionHandler::class);

        $this->assertSame($originalHandler, $restoredHandler);
        $this->assertSame($originalHandler, Exceptions::getFacadeRoot());
    }

    public function testWithoutExceptionHandlingAllowsExceptedExceptions(): void
    {
        $this->withoutExceptionHandling([NotFoundHttpException::class]);

        Route::get('/exists', function () {
            return 'ok';
        });

        // NotFoundHttpException is in the $except list, so it should be
        // rendered by the original handler rather than rethrown.
        $response = $this->get('/nonexistent');
        $response->assertNotFound();
    }

    public function testWithoutExceptionHandlingEnrichesNotFoundMessage(): void
    {
        $this->withoutExceptionHandling();

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessageIsOrContains('GET');

        $this->get('/nonexistent');
    }

    public function testHandleExceptionsIsAliasForWithoutExceptionHandling(): void
    {
        $this->handleExceptions([NotFoundHttpException::class]);

        $handler = $this->app->make(ExceptionHandler::class);

        $this->assertInstanceOf(WithoutExceptionHandlingHandler::class, $handler);

        // NotFoundHttpException should be rendered, not rethrown
        $response = $this->get('/nonexistent');
        $response->assertNotFound();
    }

    public function testWithExceptionHandlingRestoresFromFake(): void
    {
        // First fake the exception handler
        $originalHandler = $this->app->make(ExceptionHandler::class);
        $fake = new ExceptionHandlerFake($originalHandler);
        $this->app->instance(ExceptionHandler::class, $fake);

        // Now disable exception handling
        $this->withoutExceptionHandling();

        // The fake should now have the WithoutExceptionHandlingHandler set
        $currentHandler = $this->app->make(ExceptionHandler::class);
        $this->assertInstanceOf(ExceptionHandlerFake::class, $currentHandler);

        // Restore — should put back the original through the fake
        $this->withExceptionHandling();

        $currentHandler = $this->app->make(ExceptionHandler::class);
        $this->assertInstanceOf(ExceptionHandlerFake::class, $currentHandler);
    }

    public function testAssertThrowsPassesWhenExceptionIsThrown(): void
    {
        $this->assertThrows(function () {
            throw new RuntimeException('test');
        }, RuntimeException::class);
    }

    public function testAssertThrowsPassesWithMessageCheck(): void
    {
        $this->assertThrows(
            fn () => throw new RuntimeException('specific message'),
            RuntimeException::class,
            'specific'
        );
    }

    public function testAssertThrowsWithClosurePredicate(): void
    {
        $this->assertThrows(
            fn () => throw new RuntimeException('test'),
            fn (RuntimeException $e) => $e->getMessage() === 'test'
        );
    }

    public function testAssertDoesntThrowPassesWhenNoExceptionIsThrown(): void
    {
        $this->assertDoesntThrow(function () {
            // no exception
        });
    }

    public function testWithoutExceptionHandlingShouldReportReturnsFalse(): void
    {
        $this->withoutExceptionHandling();

        $handler = $this->app->make(ExceptionHandler::class);

        $this->assertFalse($handler->shouldReport(new RuntimeException));
    }

    public function testWithoutExceptionHandlingKeepsTheRetryPolicy(): void
    {
        $this->app->make(ExceptionHandler::class)->dontRetry(RuntimeException::class);

        $this->withoutExceptionHandling();

        $this->assertTrue($this->app->make(ExceptionHandler::class)->shouldStopRetries(new RuntimeException));
    }

    public function testWithoutExceptionHandlingForwardsContextForException(): void
    {
        $exception = new class('Test exception') extends RuntimeException {
            /**
             * Get the exception's context information.
             */
            public function context(): array
            {
                return ['order_id' => 42];
            }
        };

        $this->withoutExceptionHandling();

        $this->assertSame(
            ['order_id' => 42, 'exception' => $exception],
            $this->app->make(ExceptionHandler::class)->contextForException($exception)
        );
    }

    public function testThrowOnReportWithoutExceptionHandling(): void
    {
        Exceptions::fake()->throwOnReport();

        $this->withoutExceptionHandling();

        Route::get('/report-exception', function (): void {
            report(new RuntimeException('test exception'));
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('test exception');

        $this->get('/report-exception');
    }

    public function testThrowOnReportRegardlessOfExceptionHandlingSetupOrder(): void
    {
        Exceptions::fake()->throwOnReport();

        $this->withoutExceptionHandling()
            ->withExceptionHandling()
            ->withoutExceptionHandling();

        Route::get('/report-exception-after-handler-swaps', function (): void {
            report(new RuntimeException('test exception'));
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('test exception');

        $this->get('/report-exception-after-handler-swaps');
    }
}
