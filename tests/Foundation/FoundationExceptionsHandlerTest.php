<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Closure;
use Exception;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Auth\AuthManager;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Guard;
use Hypervel\Contracts\Foundation\ExceptionRenderer;
use Hypervel\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Hypervel\Contracts\Session\Session as SessionContract;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Contracts\View\View;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\MultipleRecordsFoundException;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Engine\Channel;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Configuration\Exceptions as ExceptionsConfiguration;
use Hypervel\Foundation\Exceptions\Handler;
use Hypervel\Foundation\Testing\Concerns\InteractsWithExceptionHandling;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\ResponseFactory;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Lottery;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Redactor;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Testing\Assert;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Hypervel\Validation\ValidationException;
use Hypervel\Validation\Validator;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use OutOfRangeException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Psr\Log\LoggerTrait;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use UnitEnum;
use WeakReference;

use function array_column;
use function array_intersect_key;
use function array_map;
use function array_merge;
use function file_put_contents;
use function in_array;
use function ini_set;
use function substr_count;

class FoundationExceptionsHandlerTest extends TestCase
{
    use InteractsWithExceptionHandling;
    use VerifiesDoubles;

    protected Repository $config;

    protected ViewFactory $viewFactory;

    protected Application $container;

    protected Handler $handler;

    protected Request $request;

    protected DoubleInterface $requestDouble;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = $this->getConfig();
        $this->viewFactory = Double::for(ViewFactory::class)->strict();
        $this->requestDouble = Double::for(Request::class, override: true)->strict();
        $this->request = $this->requestDouble->instance();
        $this->container = new Application;
        $this->container->singleton('config', fn (): Repository => $this->config);
        $this->container->singleton('view', fn (): ViewFactory => $this->viewFactory);
        $this->container->singleton(Request::class, fn (): Request => $this->request);

        $this->container->instance(ResponseFactoryContract::class, new ResponseFactory(
            $this->viewFactory,
            Double::for(Redirector::class)->strict(),
        ));

        Container::setInstance($this->container);
        CoroutineContext::forget(Store::CONTEXT_KEY);

        $this->handler = new Handler($this->container);
    }

    /**
     * Bind a logger that records every log call.
     */
    protected function getRealLogger(): LoggerSpy
    {
        $this->container->instance(LoggerInterface::class, $logger = new LoggerSpy);

        return $logger;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testHandlerReportsExceptionAsContext(bool $throwingCleanup): void
    {
        $logger = $this->getRealLogger();

        $this->handler->report(new RuntimeException('Exception message', 0, $throwingCleanup ? new CanceledException : null));

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('Exception message', $logger->logs[0]['message']);
        $this->assertArrayHasKey('exception', $logger->logs[0]['context']);
    }

    public function testHandlerNeverReportsCancellation(): void
    {
        $cancellation = new CanceledException('canceled');
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('log')->never();
        $logger->expects('error')->never();
        $this->container->instance(LoggerInterface::class, $logger);

        $this->assertFalse($this->handler->shouldReport($cancellation));
        $this->handler->report($cancellation);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testDefaultLoggerFailureKeepsBothErrorsVisible(bool $resolutionFails): void
    {
        $failure = new RuntimeException('logger unavailable');
        if ($resolutionFails) {
            $this->container->bind(LoggerInterface::class, static fn () => throw $failure);
        } else {
            $logger = Double::for(LoggerInterface::class)->strict();
            $logger->expects('error')->throws($failure);
            $this->container->instance(LoggerInterface::class, $logger);
        }

        $log = $this->reportAndReadErrorLog(new RuntimeException('original failure'));

        $this->assertStringContainsString('original failure', $log);
        $this->assertStringContainsString('logger unavailable', $log);
    }

    #[DataProvider('cancellations')]
    public function testHandlerPreservesCancellationFromLoggerResolution(Throwable $cancellation): void
    {
        $failure = new RuntimeException('failed');
        $this->container->bind(LoggerInterface::class, fn () => throw $cancellation);

        try {
            $this->handler->report($failure);

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[DataProvider('cancellations')]
    public function testHandlerPreservesCancellationFromDefaultContext(Throwable $cancellation): void
    {
        $guard = $this->defaultGuard();
        $guard->expects('hasUser')->returns(true);
        $guard->expects('id')->throws($cancellation);

        try {
            $this->handler->contextForException(new RuntimeException);
            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testContextIncludesOnlyAnAlreadyLoadedUser(bool $loaded): void
    {
        $guard = $this->defaultGuard();
        $guard->expects('hasUser')->returns($loaded);
        if ($loaded) {
            $guard->expects('id')->returns(0);
        }

        $context = $this->handler->contextForException(new RuntimeException);
        $this->assertSame($loaded ? ['userId' => 0] : [], array_intersect_key($context, ['userId' => true]));
    }

    public function testReportingSkipsDefaultDriverLookupUntilAGuardIsLoaded(): void
    {
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('getGuards')->returns([]);
        $auth->expects('getDefaultDriver')->never();
        $this->container->instance('auth', $auth);
        $this->getRealLogger();

        $this->assertSame('', $this->reportAndReadErrorLog(new RuntimeException));
    }

    private function defaultGuard(): DoubleInterface
    {
        $guard = Double::for(Guard::class)->strict();
        $auth = Double::for(AuthManager::class)->strict();
        $auth->expects('getDefaultDriver')->returns('web');
        $auth->expects('getGuards')->returns(['web' => $guard]);
        $this->container->instance('auth', $auth);

        return $guard;
    }

    #[DataProvider('cancellations')]
    public function testHandlerPreservesCancellationDuringRendering(Throwable $cancellation): void
    {
        try {
            $this->handler->render(Request::create('/'), $cancellation);

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[DataProvider('cancellations')]
    public function testHandlerPreservesCancellationFromCustomRenderer(Throwable $cancellation): void
    {
        $failure = new RuntimeException('failed');
        $renderer = Double::for(ExceptionRenderer::class)->strict();
        $renderer->expects('render')->with(Argument::same($failure))->throws($cancellation);
        $this->container->instance(ExceptionRenderer::class, $renderer);
        $this->config->set('app.debug', true);

        try {
            $this->handler->render(Request::create('/'), $failure);

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    #[DataProvider('cancellations')]
    public function testHandlerPreservesCancellationDuringConsoleRendering(Throwable $cancellation): void
    {
        try {
            $this->handler->renderForConsole(new BufferedOutput, $cancellation);

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testConsolePreservesDottedCommandNamesAndRemediationWithoutRepeatingSuggestions(): void
    {
        $output = new BufferedOutput;
        $this->handler->renderForConsole($output, new CommandNotFoundException('Missing "app.v2". See README.md.'));
        $this->assertStringContainsString('Missing "app.v2". See README.md', $output->fetch());

        $this->handler->renderForConsole($output, new CommandNotFoundException(
            "Command \"app.v2\" is not defined.\n\nDid you mean this?\n    app.v3",
            ['app.v3'],
        ));
        $message = $output->fetch();
        $this->assertStringContainsString('"app.v2" is not defined. Did you mean', $message);
        $this->assertSame(1, substr_count($message, 'app.v3'));
    }

    public function testReportingStateIsLocalToTheCurrentCoroutine(): void
    {
        $logger = Double::for(LoggerInterface::class)->strict();
        $this->container->instance(LoggerInterface::class, $logger);
        $exception = new RuntimeException('Exception message');
        $parentReporting = false;
        $childReporting = true;
        $completed = new Channel(1);

        $logger->expects('error')->resolves(
            function () use (
                $exception,
                &$parentReporting,
                &$childReporting,
                $completed
            ): void {
                $parentReporting = $this->handler->isReporting($exception);

                Coroutine::fork(function () use ($exception, &$childReporting, $completed): void {
                    $childReporting = $this->handler->isReporting($exception);
                    $completed->push(true);
                });

                $completed->pop();
            }
        );

        $this->handler->report($exception);

        $this->assertTrue($parentReporting);
        $this->assertFalse($childReporting);
        $this->assertFalse($this->handler->isReporting($exception));
    }

    public function testHandlerCallsContextMethodIfPresent(): void
    {
        $logger = $this->getRealLogger();

        $exception = new ContextProvidingException('Exception message');

        $this->assertSame(['foo' => 'bar', 'exception' => $exception], $this->handler->contextForException($exception));

        $this->handler->report($exception);

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('Exception message', $logger->logs[0]['message']);
        $this->assertSame('bar', $logger->logs[0]['context']['foo']);
    }

    public function testHandlerMergesInlineContextIntoLogContext(): void
    {
        $logger = $this->getRealLogger();

        $this->handler->report(new RuntimeException('Exception message'), [
            'from' => 'user@example.com',
            'subject' => 'Hello',
        ]);

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('Exception message', $logger->logs[0]['message']);
        $this->assertSame('user@example.com', $logger->logs[0]['context']['from']);
        $this->assertSame('Hello', $logger->logs[0]['context']['subject']);
    }

    public function testHandlerInlineContextOverridesExceptionContext(): void
    {
        $logger = $this->getRealLogger();

        $this->handler->report(new ContextProvidingException('Exception message'), [
            'foo' => 'overridden',
        ]);

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('overridden', $logger->logs[0]['context']['foo']);
    }

    public function testReportableCallbackReceivesInlineContext(): void
    {
        $logger = $this->getRealLogger();
        $receivedContext = null;
        $reportingDuringCallback = null;

        $this->handler->reportable(function (Throwable $e, array $context) use (&$receivedContext, &$reportingDuringCallback): bool {
            $receivedContext = $context;
            $reportingDuringCallback = $this->handler->isReporting($e);

            return false;
        });

        $this->handler->report(new RuntimeException('Exception message'), [
            'from' => 'user@example.com',
        ]);

        $this->assertIsArray($receivedContext);
        $this->assertSame('user@example.com', $receivedContext['from']);
        $this->assertArrayHasKey('exception', $receivedContext);
        $this->assertFalse($reportingDuringCallback);
        $this->assertCount(1, $logger->logs);
    }

    public function testReportingMarkerIsRestoredAfterNestedReportsAndContextFailures(): void
    {
        $logger = $this->getRealLogger();

        $outer = new RuntimeException('Outer exception');
        $inner = new RuntimeException('Inner exception');
        $failure = new RuntimeException('Context failed');
        $states = [];

        $this->handler->buildContextUsing(function (Throwable $e) use ($outer, $inner, $failure, &$states): array {
            if ($e === $inner) {
                $states['inner'] = [$this->handler->isReporting($inner), $this->handler->isReporting($outer)];

                return [];
            }

            $this->handler->report($inner);
            $states['outer after nested report'] = $this->handler->isReporting($outer);

            throw $failure;
        });

        $log = $this->reportAndReadErrorLog($outer);
        $this->assertStringContainsString('Context failed', $log);
        $this->assertSame(['Inner exception', 'Outer exception'], array_column($logger->logs, 'message'));
        $this->assertSame($inner, $logger->logs[0]['context']['exception']);
        $this->assertSame($outer, $logger->logs[1]['context']['exception']);
        $this->assertSame([true, false], $states['inner']);
        $this->assertTrue($states['outer after nested report']);
        $this->assertFalse($this->handler->isReporting($outer));
    }

    public function testFailedReporterCannotSuppressLoggingOrStopLaterReporters(): void
    {
        $logger = $this->getRealLogger();
        $original = new class('Original') extends RuntimeException {
            public function report(): never
            {
                throw new RuntimeException('Exception report failed');
            }

            public function context(): never
            {
                throw new RuntimeException('Exception context failed');
            }
        };
        $this->handler->reportable(static fn (Throwable $exception): never => throw new RuntimeException('Reporter failed'), skipDefaultLog: true);
        $reported = [];
        $this->handler->reportable(static function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        });

        $log = $this->reportAndReadErrorLog($original);

        $this->assertStringContainsString('Exception report failed', $log);
        $this->assertStringContainsString('Exception context failed', $log);
        $this->assertStringContainsString('Reporter failed', $log);
        $this->assertSame([$original], $reported);
        $this->assertSame($original, $logger->logs[0]['context']['exception']);
    }

    public function testInvalidExceptionContextDoesNotLoseTheOriginalReport(): void
    {
        $logger = $this->getRealLogger();
        $original = new class extends RuntimeException {
            public function context(): ?array
            {
                return null;
            }
        };

        $this->assertStringContainsString('TypeError', $this->reportAndReadErrorLog($original));
        $this->assertSame($original, $logger->logs[0]['context']['exception']);
    }

    private function reportAndReadErrorLog(Throwable $exception, ?Handler $handler = null): string
    {
        $path = ParallelTesting::tempDir('FoundationExceptionsHandlerTest') . '.log';
        $previous = ini_set('error_log', $path);
        $this->assertNotFalse($previous);
        try {
            file_put_contents($path, '');
            ($handler ?? $this->handler)->report($exception);

            return file_get_contents($path);
        } finally {
            ini_set('error_log', $previous);
            unlink($path);
        }
    }

    #[DataProvider('cancellations')]
    public function testReporterCancellationStopsReporting(Throwable $cancellation): void
    {
        $logger = $this->getRealLogger();
        $this->handler->reportable(static fn (Throwable $exception): never => throw $cancellation);

        try {
            $this->handler->report(new RuntimeException);
            $this->fail('The reporter cancellation was lost.');
        } catch (Throwable $failure) {
            $this->assertSame($cancellation, $failure);
        }

        $this->assertSame([], $logger->logs);
    }

    public function testHandlerReportsExceptionWhenUnReportable(): void
    {
        $logger = $this->getRealLogger();

        $this->handler->report(new UnReportableException('Exception message'));

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('Exception message', $logger->logs[0]['message']);
        $this->assertArrayHasKey('exception', $logger->logs[0]['context']);
    }

    public function testHandlerReportsExceptionWithCustomLogLevel(): void
    {
        $logger = $this->getRealLogger();

        $this->handler->level(InvalidArgumentException::class, LogLevel::CRITICAL);
        $this->handler->level(OutOfRangeException::class, 'custom');

        $this->handler->report(new InvalidArgumentException('Critical message'));
        $this->handler->report(new RuntimeException('Error message'));
        $this->handler->report(new OutOfRangeException('Custom message'));

        $this->assertCount(3, $logger->logs);

        $this->assertSame('critical', $logger->logs[0]['level']);
        $this->assertSame('Critical message', $logger->logs[0]['message']);
        $this->assertArrayHasKey('exception', $logger->logs[0]['context']);

        $this->assertSame('error', $logger->logs[1]['level']);
        $this->assertSame('Error message', $logger->logs[1]['message']);
        $this->assertArrayHasKey('exception', $logger->logs[1]['context']);

        $this->assertSame('custom', $logger->logs[2]['level']);
        $this->assertSame('Custom message', $logger->logs[2]['message']);
        $this->assertArrayHasKey('exception', $logger->logs[2]['context']);
    }

    public function testHandlerReportsExceptionWithInlineLogLevel(): void
    {
        $logger = $this->getRealLogger();

        $this->handler->level(InvalidArgumentException::class, LogLevel::CRITICAL);

        $this->handler->report(
            new InvalidArgumentException('Warning message'),
            ['from' => 'user@example.com'],
            LogLevel::WARNING,
        );

        $this->assertCount(1, $logger->logs);
        $this->assertSame(LogLevel::WARNING, $logger->logs[0]['level']);
        $this->assertSame('Warning message', $logger->logs[0]['message']);
        $this->assertSame('user@example.com', $logger->logs[0]['context']['from']);
    }

    public function testHandlerIgnoresNotReportableExceptions(): void
    {
        $logger = Double::for(LoggerInterface::class)->strict();
        $this->container->instance(LoggerInterface::class, $logger);
        $logger->expects('log')->never();
        $logger->expects('error')->never();

        $this->handler->ignore(RuntimeException::class);

        $this->handler->report(new RuntimeException('Exception message'));
    }

    public function testHandlerStopsRetriesForConfiguredExceptionTypes(): void
    {
        $this->handler->dontRetry([
            InvalidArgumentException::class,
            OutOfRangeException::class,
        ]);

        $this->assertTrue($this->handler->shouldStopRetries(new InvalidArgumentException));
        $this->assertTrue($this->handler->shouldStopRetries(new OutOfRangeException));
        $this->assertFalse($this->handler->shouldStopRetries(new RuntimeException));
    }

    public function testHandlerStopsRetriesWhenConfiguredCallbackMatches(): void
    {
        $this->handler->dontRetryWhen(new StopRetriesForRuntimeExceptions);

        $this->assertTrue($this->handler->shouldStopRetries(new RuntimeException));
        $this->assertFalse($this->handler->shouldStopRetries(new InvalidArgumentException));
    }

    public function testHandlerOnlyInvokesRetryCallbackForItsDeclaredExceptionType(): void
    {
        $invocations = 0;

        $this->handler->dontRetryWhen(function (RuntimeException $exception) use (&$invocations): bool {
            ++$invocations;

            return true;
        });

        $this->assertFalse($this->handler->shouldStopRetries(new InvalidArgumentException));
        $this->assertSame(0, $invocations);
        $this->assertTrue($this->handler->shouldStopRetries(new RuntimeException));
        $this->assertSame(1, $invocations);
    }

    public function testEachMatchingRegistrationRunsOnceForOverlappingAndIntersectionTypes(): void
    {
        $calls = $reports = [];
        $callback = static function (RuntimeException|Exception $exception) use (&$calls): null {
            $calls[] = $exception;

            return null;
        };
        $this->handler->throttleUsing($callback)->renderable($callback);
        $this->handler->renderable(static fn (Throwable $exception) => new SymfonyResponse);
        $reporter = static function ((RuntimeException&RetryTerminalFailure)|InvalidArgumentException $exception) use (&$reports): void {
            $reports[] = $exception;
        };
        $this->handler->reportable($reporter, skipDefaultLog: true)->reportable($reporter);
        $exception = new RetryTerminalRuntimeException;

        $this->handler->report($exception);
        $this->handler->render($this->request, $exception);

        $this->assertSame([$exception, $exception], $calls);
        $this->assertSame([$exception, $exception], $reports);
    }

    public function testUntypedThrottleFailsAtRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->handler->throttleUsing(static fn () => Lottery::odds(0, 1));
    }

    public function testHandlerInvokesThrowableTypedRetryCallbackForEveryException(): void
    {
        $this->handler->dontRetryWhen(static fn (Throwable $exception): bool => true);

        $this->assertTrue($this->handler->shouldStopRetries(new InvalidArgumentException));
    }

    public function testHandlerInvokesUntypedRetryCallbackForEveryException(): void
    {
        $exception = new InvalidArgumentException;
        $received = null;

        $this->handler->dontRetryWhen(function ($receivedException) use (&$received): bool {
            $received = $receivedException;

            return true;
        });

        $this->assertTrue($this->handler->shouldStopRetries($exception));
        $this->assertSame($exception, $received);
    }

    public function testHandlerInvokesRetryCallbackWithoutParametersForEveryException(): void
    {
        $this->handler->dontRetryWhen(static fn (): bool => true);

        $this->assertTrue($this->handler->shouldStopRetries(new InvalidArgumentException));
    }

    public function testHandlerOnlyInvokesRetryCallbackWhenExceptionMatchesIntersectionType(): void
    {
        $invocations = 0;

        $this->handler->dontRetryWhen(function (RuntimeException&RetryTerminalFailure $exception) use (&$invocations): bool {
            ++$invocations;

            return true;
        });

        $this->assertFalse($this->handler->shouldStopRetries(new InvalidArgumentException));
        $this->assertSame(0, $invocations);
        $this->assertTrue($this->handler->shouldStopRetries(new RetryTerminalRuntimeException));
        $this->assertSame(1, $invocations);
    }

    public function testHandlerInvokesRetryCallbackWhenExceptionMatchesDnfType(): void
    {
        $this->handler->dontRetryWhen(
            static fn ((RuntimeException&RetryTerminalFailure)|InvalidArgumentException $exception): bool => true
        );

        $this->assertTrue($this->handler->shouldStopRetries(new RetryTerminalRuntimeException));
        $this->assertTrue($this->handler->shouldStopRetries(new InvalidArgumentException));
        $this->assertFalse($this->handler->shouldStopRetries(new OutOfRangeException));
    }

    public function testHandlerInvokesRetryCallbackWhenExceptionMatchesAllIntersectionDnfType(): void
    {
        $this->handler->dontRetryWhen(
            static fn ((RuntimeException&RetryTerminalFailure)|(InvalidArgumentException&RetrySecondaryTerminalFailure) $exception): bool => true
        );

        $this->assertTrue($this->handler->shouldStopRetries(new RetryTerminalRuntimeException));
        $this->assertTrue($this->handler->shouldStopRetries(new RetryTerminalInvalidArgumentException));
        $this->assertFalse($this->handler->shouldStopRetries(new OutOfRangeException));
    }

    public function testHandlerCallsReportMethodWithDependencies(): void
    {
        $reporter = Double::for(ReportingService::class)->strict();
        $this->container->instance(ReportingService::class, $reporter);
        $reporter->expects('send')->with('Exception message');

        $logger = $this->getRealLogger();

        $this->handler->report(new ReportableException('Exception message'));

        $this->assertSame('Exception message', $logger->logs[0]['message']);
    }

    public function testHandlerReportsExceptionUsingCallableClass(): void
    {
        $reporter = Double::for(ReportingService::class)->strict();
        $reporter->expects('send')->with('Exception message');

        $logger = Double::for(LoggerInterface::class)->strict();
        $this->container->instance(LoggerInterface::class, $logger);
        $logger->expects('log')->never();
        $logger->expects('error')->never();

        $this->handler->reportable(new CustomReporter($reporter), skipDefaultLog: true);

        $this->handler->report(new CustomException('Exception message'));
    }

    public function testShouldReturnJson(): void
    {
        $e = new Exception('My custom error message');

        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $shouldReturnJson = (fn (): bool => $this->shouldReturnJson($request, $e))->call($this->handler);
        $this->assertTrue($shouldReturnJson);

        $request = Request::create('/');

        $shouldReturnJson = (fn (): bool => $this->shouldReturnJson($request, $e))->call($this->handler);
        $this->assertFalse($shouldReturnJson);
    }

    public function testShouldReturnJsonWhen(): void
    {
        $this->requestDouble->expects('expectsJson')->never();
        $exception = new Exception('My custom error message');

        $request = $this->request;

        $this->handler->shouldRenderJsonWhen(function ($r, $e) use ($request, $exception) {
            $this->assertSame($request, $r);
            $this->assertSame($exception, $e);

            return true;
        });

        $shouldReturnJson = (fn () => $this->shouldReturnJson($request, $exception))->call($this->handler);
        $this->assertTrue($shouldReturnJson);

        $this->handler->shouldRenderJsonWhen(function ($r, $e) use ($request, $exception) {
            $this->assertSame($request, $r);
            $this->assertSame($exception, $e);

            return false;
        });

        $shouldReturnJson = (fn () => $this->shouldReturnJson($request, $exception))->call($this->handler);
        $this->assertFalse($shouldReturnJson);

        $this->assertSame(6, Assert::getCount());
    }

    public function testUnauthenticatedJsonRequestReturnsJsonResponse(): void
    {
        $this->requestDouble->expects('expectsJson')->returns(true);

        $response = $this->handler->render($this->request, new AuthenticationException);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertJsonStringEqualsJsonString(
            '{"message":"Unauthenticated."}',
            (string) $response->getContent(),
        );
    }

    public function testUnauthenticatedRequestWithoutRedirectReturnsNoContent(): void
    {
        AuthenticationException::redirectUsing(static fn (): null => null);
        $this->requestDouble->expects('expectsJson')->returns(false);

        $response = $this->handler->render($this->request, new AuthenticationException);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    public function testUnauthenticatedRequestWithRedirectReturnsGuestRedirect(): void
    {
        AuthenticationException::redirectUsing(static fn (): string => '/login');
        $this->requestDouble->expects('expectsJson')->returns(false);

        $redirector = Double::for(Redirector::class)->strict();
        $redirector->expects('guest')
            ->with('/login')
            ->returns(new RedirectResponse('/login'));
        $this->container->instance('redirect', $redirector);

        $response = $this->handler->render($this->request, new AuthenticationException);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->headers->get('Location'));
    }

    public function testReturnsJsonWithStackTraceWhenAjaxRequestAndDebugTrue(): void
    {
        $this->config->set('app.debug', true);

        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $response = $this->handler->render($request, new Exception('My custom error message'))->getContent();

        $this->assertStringNotContainsString('<!DOCTYPE html>', $response);
        $this->assertStringContainsString('"message": "My custom error message"', $response);
        $this->assertStringContainsString('"file":', $response);
        $this->assertStringContainsString('"line":', $response);
        $this->assertStringContainsString('"trace":', $response);
    }

    public function testReturnsCustomResponseFromRenderableCallback(): void
    {
        $this->handler->renderable(function (CustomException $e, $request) {
            $this->assertSame($this->request, $request);

            return response()->json(['response' => 'My custom exception response']);
        });

        $response = $this->handler->render($this->request, new CustomException)->getContent();

        $this->assertSame('{"response":"My custom exception response"}', $response);
    }

    public function testReturnsCustomResponseFromCallableClass(): void
    {
        $this->handler->renderable(new CustomRenderer);

        $response = $this->handler->render($this->request, new CustomException)->getContent();

        $this->assertSame('{"response":"The CustomRenderer response"}', $response);
    }

    public function testReturnsResponseFromRenderableException(): void
    {
        $response = $this->handler->render(Request::create('/'), new RenderableException)->getContent();

        $this->assertSame('{"response":"My renderable exception response"}', $response);
    }

    public function testReturnsResponseFromMappedRenderableException(): void
    {
        $this->handler->map(RuntimeException::class, RenderableException::class);

        $response = $this->handler->render(Request::create('/'), new RuntimeException)->getContent();

        $this->assertSame('{"response":"My renderable exception response"}', $response);
    }

    public function testShouldntRetryDefaultsToFalse(): void
    {
        $this->assertFalse($this->handler->shouldStopRetries(new CustomException));
    }

    public function testShouldntRetryUsesRegisteredExceptionClass(): void
    {
        $this->handler->dontRetry(CustomException::class);

        $this->assertTrue($this->handler->shouldStopRetries(new CustomException));
    }

    public function testShouldntRetryUsesRegisteredCallback(): void
    {
        $this->handler->dontRetryWhen(function (CustomException $e): bool {
            return true;
        });

        $this->assertTrue($this->handler->shouldStopRetries(new CustomException));
    }

    public function testShouldntRetryIgnoresFalseCallbackResult(): void
    {
        $this->handler->dontRetryWhen(function (CustomException $e): bool {
            return false;
        });

        $this->assertFalse($this->handler->shouldStopRetries(new CustomException));
    }

    public function testReturnsCustomResponseWhenExceptionImplementsResponsable(): void
    {
        $response = $this->handler->render($this->request, new ResponsableException)->getContent();

        $this->assertSame('{"response":"My responsable exception response"}', $response);
    }

    public function testReturnsJsonWithoutStackTraceWhenAjaxRequestAndDebugFalseAndExceptionMessageIsMasked(): void
    {
        $this->config->set('app.debug', false);

        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $response = $this->handler->render($request, new Exception('This error message should not be visible'))->getContent();

        $this->assertStringContainsString('"message": "Server Error"', $response);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $response);
        $this->assertStringNotContainsString('This error message should not be visible', $response);
        $this->assertStringNotContainsString('"file":', $response);
        $this->assertStringNotContainsString('"line":', $response);
        $this->assertStringNotContainsString('"trace":', $response);
    }

    public function testReturnsJsonWithoutStackTraceWhenAjaxRequestAndDebugFalseAndHttpExceptionErrorIsShown(): void
    {
        $this->config->set('app.debug', false);

        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $response = $this->handler->render($request, new HttpException(403, 'My custom error message'))->getContent();

        $this->assertStringContainsString('"message": "My custom error message"', $response);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $response);
        $this->assertStringNotContainsString('"message": "Server Error"', $response);
        $this->assertStringNotContainsString('"file":', $response);
        $this->assertStringNotContainsString('"line":', $response);
        $this->assertStringNotContainsString('"trace":', $response);
    }

    public function testReturnsJsonWithoutStackTraceWhenAjaxRequestAndDebugFalseAndAccessDeniedHttpExceptionErrorIsShown(): void
    {
        $this->config->set('app.debug', false);

        $request = Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

        $response = $this->handler->render($request, new AccessDeniedHttpException('My custom error message'))->getContent();

        $this->assertStringContainsString('"message": "My custom error message"', $response);
        $this->assertStringNotContainsString('<!DOCTYPE html>', $response);
        $this->assertStringNotContainsString('"message": "Server Error"', $response);
        $this->assertStringNotContainsString('"file":', $response);
        $this->assertStringNotContainsString('"line":', $response);
        $this->assertStringNotContainsString('"trace":', $response);
    }

    public function testValidateFileMethod(): void
    {
        $argumentExpected = ['input' => 'My input value'];
        $argumentActual = null;

        $session = Double::for(Store::class)->strict();
        $session->allows('get')->with('errors', Argument::type(ViewErrorBag::class))->returns(new MessageBag(['error' => 'My custom validation exception']));
        $session->expects('flash')->with('errors', Argument::type(ViewErrorBag::class));
        $session->expects('flashInput')->with(Argument::capture($argumentActual));
        CoroutineContext::set(Store::CONTEXT_KEY, $session);
        $this->container->instance(SessionContract::class, $session);

        $this->container->singleton('redirect', function () use ($session): Redirector {
            $redirector = Double::for(Redirector::class)->strict();

            $redirect = new RedirectResponse('http://localhost/');
            $redirect->setSession($session);
            $redirector->expects('to')
                ->returns($redirect);

            return $redirector;
        });

        $file = new UploadedFile(__FILE__, 'photo.jpg', null, null, true);

        $request = Request::create('/', 'POST', $argumentExpected, [], ['photo' => $file]);

        $validator = Double::for(Validator::class)->strict();
        $validator->expects('errors')->times(2)->returns(new MessageBag(['error' => 'My custom validation exception']));

        $validationException = new ValidationException($validator);
        $validationException->redirectTo = '/';

        $this->handler->render($request, $validationException);

        $this->assertEquals($argumentExpected, $argumentActual);
    }

    public function testInvalidLeavesNamedInputsOutOfFlashedInputAtAnyDepth(): void
    {
        $session = new Store('test', new ArraySessionHandler(60), redactor: new Redactor(['card']));
        CoroutineContext::set(Store::CONTEXT_KEY, $session);
        $this->container->instance(SessionContract::class, $session);

        $this->container->singleton('redirect', function () use ($session): Redirector {
            $redirector = Double::for(Redirector::class)->strict();

            $redirect = new RedirectResponse('http://localhost/');
            $redirect->setSession($session);
            $redirector->expects('to')->returns($redirect);

            return $redirector;
        });

        $request = Request::create('/', 'POST', [
            'name' => 'Taylor',
            'password' => 'root',
            'account' => ['email' => 'taylor@example.com', 'password' => 'nested'],
            'users' => [['name' => 'First', 'password' => 'listed', 'token' => 'secret']],
            'billing' => ['card' => '4242', 'name' => 'Taylor'],
            'shipping' => ['card' => 'also private', 'postcard' => 'kept'],
        ]);

        $validator = Double::for(Validator::class)->strict();
        $validator->expects('errors')->times(2)->returns(new MessageBag(['error' => 'My custom validation exception']));

        $validationException = new ValidationException($validator);
        $validationException->redirectTo = '/';

        $this->handler->render($request, $validationException);

        $this->assertSame([
            'name' => 'Taylor',
            'account' => ['email' => 'taylor@example.com'],
            'users' => [['name' => 'First']],
            'billing' => ['name' => 'Taylor'],
            'shipping' => ['postcard' => 'kept'],
        ], $session->getOldInput());
    }

    public function testInvalidUsesErrorBagWhenStringAndFallsBackWhenNotString(): void
    {
        $errorBagActual = null;
        CoroutineContext::set(Store::CONTEXT_KEY, Double::for(Store::class)->strict());

        $this->container->singleton('redirect', function () use (&$errorBagActual): Redirector {
            $redirector = Double::for(Redirector::class)->strict();
            $responder = Double::for(new RedirectResponse('/'))->passthru();
            $redirector->expects('to')->times(2)->returns($responder);
            $responder->expects('withInput')->times(2)->returns($responder);
            $responder->expects('withErrors')->times(2)->with(
                Argument::any(),
                Argument::capture($errorBagActual)
            )->returns($responder);

            return $redirector;
        });

        $validator = Double::for(Validator::class)->strict();
        $validator->expects('errors')->times(3)->returns(new MessageBag(['error' => 'My custom validation exception']));

        $validationException = new ValidationException($validator);
        $validationException->redirectTo = '/';
        $validationException->errorBag = 'default_bag';

        $request = Request::create('/', 'POST', ['_error_bag' => 'custom_bag']);
        $this->handler->render($request, $validationException);
        $this->assertSame('custom_bag', $errorBagActual);

        $request = Request::create('/', 'POST', ['_error_bag' => ['invalid_array_bag']]);
        $this->handler->render($request, $validationException);
        $this->assertSame('default_bag', $errorBagActual);
    }

    public function testSuspiciousOperationReturns400WithoutReporting(): void
    {
        $this->config->set('app.debug', true);
        $this->requestDouble->expects('expectsJson')->returns(true);

        $response = $this->handler->render($this->request, new SuspiciousOperationException('Invalid method override "__CONSTRUCT"'));

        $this->assertEquals(400, $response->getStatusCode());
        $this->assertStringContainsString('"message": "Bad request."', $response->getContent());

        $logger = Double::for(LoggerInterface::class)->strict();
        $this->container->instance(LoggerInterface::class, $logger);
        $logger->expects('log')->never();
        $logger->expects('error')->never();

        $this->handler->report(new SuspiciousOperationException('Invalid method override "__CONSTRUCT"'));
    }

    public function testRecordsNotFoundReturns404WithoutReporting(): void
    {
        $this->config->set('app.debug', true);
        $this->requestDouble->expects('expectsJson')->returns(true);

        $response = $this->handler->render($this->request, new RecordsNotFoundException);

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertStringContainsString('"message": "Not found."', $response->getContent());

        $logger = Double::for(LoggerInterface::class)->strict();
        $this->container->instance(LoggerInterface::class, $logger);
        $logger->expects('log')->never();
        $logger->expects('error')->never();

        $this->handler->report(new RecordsNotFoundException);
    }

    public function testMultipleRecordsFoundIsReported(): void
    {
        $logger = $this->getRealLogger();

        $this->handler->report(new MultipleRecordsFoundException(2));

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('2 records were found.', $logger->logs[0]['message']);
        $this->assertArrayHasKey('exception', $logger->logs[0]['context']);
    }

    public function testItReturnsSpecificErrorViewIfExists(): void
    {
        $this->container->instance(ViewFactory::class, new FakeErrorViewFactory(['errors::502']));

        $handler = new class($this->container) extends Handler {
            /**
             * Get the matching HTTP error view.
             */
            public function getErrorView(HttpException $e): ?string
            {
                return $this->getHttpExceptionView($e);
            }
        };

        $this->assertSame('errors::502', $handler->getErrorView(new HttpException(502)));
    }

    public function testItReturnsFallbackErrorViewIfExists(): void
    {
        $this->container->instance(ViewFactory::class, new FakeErrorViewFactory(['errors::5xx']));

        $handler = new class($this->container) extends Handler {
            /**
             * Get the matching HTTP error view.
             */
            public function getErrorView(HttpException $e): ?string
            {
                return $this->getHttpExceptionView($e);
            }
        };

        $this->assertSame('errors::5xx', $handler->getErrorView(new HttpException(502)));
    }

    public function testItReturnsNullIfNoErrorViewExists(): void
    {
        $this->container->instance(ViewFactory::class, new FakeErrorViewFactory([]));

        $handler = new class($this->container) extends Handler {
            /**
             * Get the matching HTTP error view.
             */
            public function getErrorView(HttpException $e): ?string
            {
                return $this->getHttpExceptionView($e);
            }
        };

        $this->assertNull($handler->getErrorView(new HttpException(404)));
    }

    /**
     * Render a failing error view with the given debug setting.
     */
    private function executeScenarioWhereErrorViewThrowsWhileRenderingAndDebugIs(bool $debug): void
    {
        $viewFactory = new FakeErrorViewFactory(
            ['errors::404'],
            new Exception('Rendering this view throws an exception')
        );

        $this->container->instance(ViewFactory::class, $viewFactory);
        $this->container->instance(ResponseFactoryContract::class, new ResponseFactory(
            $viewFactory,
            Double::for(Redirector::class)->strict(),
        ));

        $this->config->set('app.debug', $debug);

        $handler = new class($this->container) extends Handler {
            /**
             * Skip registering view paths for the mocked factory.
             */
            protected function registerErrorViewPaths(): void
            {
            }

            /**
             * Render the HTTP exception response.
             */
            public function getErrorView(HttpException $e): SymfonyResponse
            {
                return $this->renderHttpException($e);
            }
        };

        $this->assertInstanceOf(SymfonyResponse::class, $handler->getErrorView(new HttpException(404)));
    }

    public function testItDoesNotCrashIfErrorViewThrowsWhileRenderingAndDebugFalse(): void
    {
        // When debug is false, the exception thrown while rendering the error view
        // should not bubble as this may trigger an infinite loop.
        $logger = $this->getRealLogger();

        $this->executeScenarioWhereErrorViewThrowsWhileRenderingAndDebugIs(false);

        $this->assertCount(1, $logger->logs);
        $this->assertSame('error', $logger->logs[0]['level']);
        $this->assertSame('Rendering this view throws an exception', $logger->logs[0]['message']);
    }

    public function testItDoesNotCrashIfErrorViewThrowsWhileRenderingAndDebugTrue(): void
    {
        // When debug is true, it is OK to bubble the exception thrown while rendering
        // the error view as the debug handler should handle this gracefully.

        $this->expectExceptionObject(new Exception('Rendering this view throws an exception'));
        $this->executeScenarioWhereErrorViewThrowsWhileRenderingAndDebugIs(true);
    }

    #[DataProvider('cancellations')]
    public function testErrorViewCancellationEscapesWithoutReportingOrFallback(Throwable $cancellation): void
    {
        $this->viewFactory->expects('exists')->with('errors::404')->returns(true);
        $this->viewFactory->expects('make')->throws($cancellation);
        $handler = new class($this->container) extends Handler {
            public bool $reported = false;

            public function renderHttpExceptionForTest(HttpException $exception): SymfonyResponse
            {
                return $this->renderHttpException($exception);
            }

            public function report(Throwable $e, array $context = [], ?string $level = null): void
            {
                $this->reported = true;
            }

            protected function registerErrorViewPaths(): void
            {
            }
        };

        try {
            $handler->renderHttpExceptionForTest(new HttpException(404));

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertFalse($handler->reported);
    }

    /**
     * Provide direct cancellation and cancellation carried by throwing cleanup.
     */
    public static function cancellations(): array
    {
        return [
            'direct' => [new CanceledException('canceled')],
            'cleanup' => [new RuntimeException('cleanup failed', 0, new CanceledException('canceled'))],
        ];
    }

    public function testAssertExceptionIsThrown(): void
    {
        $this->assertThrows(function () {
            throw new Exception;
        });
        $this->assertThrows(function () {
            throw new CustomException;
        });
        $this->assertThrows(function () {
            throw new CustomException;
        }, CustomException::class);
        $this->assertThrows(function () {
            throw new Exception('Some message.');
        }, expectedMessage: 'Some message.');
        $this->assertThrows(function () {
            throw new CustomException('Some message.');
        }, expectedMessage: 'Some message.');
        $this->assertThrows(function () {
            throw new CustomException('Some message.');
        }, expectedClass: CustomException::class, expectedMessage: 'Some message.');

        try {
            $this->assertThrows(function () {
                throw new Exception;
            }, CustomException::class);
            $testFailed = true;
        } catch (AssertionFailedError) {
            $testFailed = false;
        }

        if ($testFailed) {
            Assert::fail('assertThrows failed: non matching exceptions are thrown.');
        }

        try {
            $this->assertThrows(function () {
                throw new Exception('Some message.');
            }, expectedClass: Exception::class, expectedMessage: 'Other message.');
            $testFailed = true;
        } catch (AssertionFailedError) {
            $testFailed = false;
        }

        if ($testFailed) {
            Assert::fail('assertThrows failed: non matching message are thrown.');
        }

        $this->assertThrows(function () {
            throw new CustomException('Some message.');
        }, function (CustomException $exception) {
            return $exception->getMessage() === 'Some message.';
        });

        try {
            $this->assertThrows(function () {
                throw new CustomException('Some message.');
            }, function (CustomException $exception) {
                return false;
            });
            $testFailed = true;
        } catch (AssertionFailedError) {
            $testFailed = false;
        }

        if ($testFailed) {
            Assert::fail('assertThrows failed: exception callback succeeded.');
        }

        try {
            $this->assertThrows(function () {
                throw new Exception('Some message.');
            }, function (CustomException $exception) {
                return true;
            });
            $testFailed = true;
        } catch (AssertionFailedError) {
            $testFailed = false;
        }

        if ($testFailed) {
            Assert::fail('assertThrows failed: non matching exceptions are thrown.');
        }
    }

    public function testAssertNoExceptionIsThrown(): void
    {
        try {
            $this->assertDoesntThrow(function () {
                throw new Exception;
            });

            $testFailed = true;
        } catch (AssertionFailedError) {
            $testFailed = false;
        }

        if ($testFailed) {
            Assert::fail('assertDoesntThrow failed: thrown exception was not detected.');
        }

        try {
            $this->assertDoesntThrow(function () {
            });

            $testFailed = false;
        } catch (AssertionFailedError) {
            $testFailed = true;
        }

        if ($testFailed) {
            Assert::fail('assertDoesntThrow failed: exception was detected while no exception was thrown.');
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testRejectedReportsAreNotSampledAgain(bool $mapped): void
    {
        if ($mapped) {
            $this->handler->map(RuntimeException::class, static fn (RuntimeException $exception): Exception => new Exception('mapped', 0, $exception));
        }
        $evaluations = 0;
        $this->handler->throttleUsing(static function (Throwable $exception) use (&$evaluations): Lottery {
            return Lottery::odds(++$evaluations === 1 ? 0 : 1, 1);
        });
        $logger = $this->getRealLogger();
        $exception = new RuntimeException;

        $this->assertTrue($this->handler->shouldReport($exception));
        $this->handler->report($exception);
        $this->handler->report($exception);

        $this->assertFalse($this->handler->shouldReport($exception));
        $this->assertSame(1, $evaluations);
        $this->assertSame([], $logger->logs);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testItCanDedupeExceptions(bool $mapped): void
    {
        $reported = [];
        if ($mapped) {
            $this->handler->map(RuntimeException::class, static fn (RuntimeException $exception): Exception => new Exception('mapped', 0, $exception));
        }

        $this->handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        $this->handler->report($one = new RuntimeException('foo'));
        $this->handler->report($one);
        $this->handler->report($two = new RuntimeException('foo'));

        $this->assertSame([$one, $two], $mapped
            ? array_map(static fn (Throwable $exception): Throwable => $exception->getPrevious(), $reported)
            : $reported);
        $this->assertTrue($this->handler->shouldReport($one));
    }

    public function testItDedupesExceptionsMappedToTheSameCause(): void
    {
        $reported = [];
        $this->handler->map(RuntimeException::class, static fn (RuntimeException $exception): Throwable => $exception->getPrevious());
        $this->handler->reportable(static function (Throwable $exception) use (&$reported): void {
            $reported[] = $exception;
        }, skipDefaultLog: true);
        $cause = new Exception('shared cause');

        $this->handler->report(new RuntimeException('first wrapper', 0, $cause));
        $this->handler->report(new RuntimeException('second wrapper', 0, $cause));

        $this->assertSame([$cause], $reported);
    }

    public function testItDedupesByObjectIdentityNotEquality(): void
    {
        $reported = [];
        $this->handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        // Create two exceptions at the same file and line so they are loosely equal.
        $one = new RuntimeException('foo');
        $two = new RuntimeException('foo');
        $this->assertEquals($one, $two, 'Precondition: exceptions should be loosely equal');
        $this->assertNotSame($one, $two, 'Precondition: exceptions should be different objects');

        $this->handler->report($one);
        $this->handler->report($two);

        $this->assertSame([$one, $two], $reported);
    }

    public function testDedupeMapIsPerRequestContext(): void
    {
        $reported = [];
        $this->handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        $exception = new RuntimeException('foo');
        $this->handler->report($exception);
        $this->handler->report($exception);

        $this->assertCount(1, $reported);

        // Simulate a new request by clearing the Context key.
        CoroutineContext::forget(Handler::REPORTED_EXCEPTION_MAP_CONTEXT_KEY);

        $this->handler->report($exception);

        $this->assertCount(2, $reported);
        $this->assertSame([$exception, $exception], $reported);
    }

    public function testDedupeMapDoesNotPreventGarbageCollection(): void
    {
        $this->handler->reportable(static function (Throwable $e): void {
        }, skipDefaultLog: true);

        $ref = null;
        (function () use (&$ref) {
            $exception = new RuntimeException('foo');
            $ref = WeakReference::create($exception);
            $this->handler->report($exception);
        })();

        // The exception is no longer referenced by any variable except the WeakMap.
        // WeakMap entries should not prevent garbage collection.
        $this->assertNull($ref->get());
    }

    public function testItCanSkipExceptionReportingUsingCallback(): void
    {
        $reported = [];
        $e1 = new RuntimeException('foo');
        $e2 = new RuntimeException('bar');

        $this->handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        $this->handler->dontReportWhen(static fn (LogicException $e): bool => true);
        $this->handler->dontReportWhen(static fn (RuntimeException $e): bool => $e->getMessage() === 'foo');

        $this->handler->report($e1);
        $this->handler->report($e2);
        $this->handler->report($e1);

        $this->assertSame($reported, [$e2]);
    }

    public function testFailedFilterLeavesLaterFiltersInControl(): void
    {
        $logger = $this->getRealLogger();
        $this->handler->dontReportWhen(static fn (Throwable $e): never => throw new LogicException('Filter failed'));
        $this->handler->dontReportWhen(static fn (RuntimeException $e): bool => true);

        $this->assertStringContainsString('Filter failed', $this->reportAndReadErrorLog(new RuntimeException));
        $this->assertSame([], $logger->logs);
    }

    public function testItDoesNotThrottleExceptionsByDefault(): void
    {
        $reported = [];
        $this->handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        for ($i = 0; $i < 100; ++$i) {
            $this->handler->report(new RuntimeException("Exception {$i}"));
        }

        $this->assertCount(100, $reported);
    }

    public function testItDoesNotThrottleExceptionsWhenNullReturned(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return null;
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        for ($i = 0; $i < 100; ++$i) {
            $handler->report(new RuntimeException("Exception {$i}"));
        }

        $this->assertCount(100, $reported);
    }

    public function testItDoesNotThrottleExceptionsWhenUnlimitedLimit(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return Limit::none();
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        for ($i = 0; $i < 100; ++$i) {
            $handler->report(new RuntimeException("Exception {$i}"));
        }

        $this->assertCount(100, $reported);
    }

    public function testItCanSampleExceptionsByClass(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return match (true) {
                    $e instanceof RuntimeException => Lottery::odds(2, 10),
                    default => parent::throttle($e),
                };
            }
        };
        Lottery::forceResultWithSequence([
            true, false, false, false, false,
            true, false, false, false, false,
        ]);
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        for ($i = 0; $i < 10; ++$i) {
            $handler->report(new Exception("Exception {$i}"));
            $handler->report(new RuntimeException("RuntimeException {$i}"));
        }

        [$runtimeExceptions, $baseExceptions] = collect($reported)->partition(fn ($e) => $e instanceof RuntimeException);
        $this->assertCount(10, $baseExceptions);
        $this->assertCount(2, $runtimeExceptions);
    }

    public function testItRescuesExceptionsWhileThrottlingAndReports(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                throw new RuntimeException('Something went wrong in the throttle method.');
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);

        $log = $this->reportAndReadErrorLog(new Exception('Something in the app went wrong.'), $handler);
        $this->assertStringContainsString('Something went wrong in the throttle method.', $log);

        $this->assertCount(1, $reported);
        $this->assertSame('Something in the app went wrong.', $reported[0]->getMessage());
    }

    public function testHandlerPreservesCancellationFromThrottlePolicy(): void
    {
        $cancellation = new CanceledException('canceled');
        $handler = new class($this->container, $cancellation) extends Handler {
            public function __construct(Application $container, private CanceledException $cancellation)
            {
                parent::__construct($container);
            }

            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                throw $this->cancellation;
            }
        };

        try {
            $handler->report(new RuntimeException('failed'));

            $this->fail('The cancellation was not preserved.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testItRescuesExceptionsIfThereIsAnIssueResolvingTheRateLimiter(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return Limit::perDay(1);
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);
        $resolved = false;
        $this->container->bind(RateLimiter::class, function () use (&$resolved) {
            $resolved = true;

            throw new Exception('Error resolving rate limiter.');
        });

        $log = $this->reportAndReadErrorLog(new Exception('Something in the app went wrong.'), $handler);
        $this->assertStringContainsString('Error resolving rate limiter.', $log);

        $this->assertTrue($resolved);
        $this->assertCount(1, $reported);
        $this->assertSame('Something in the app went wrong.', $reported[0]->getMessage());
    }

    public function testItRescuesExceptionsIfThereIsAnIssueWithTheRateLimiter(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return Limit::perDay(1);
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);
        $this->container->instance(RateLimiter::class, $limiter = new class($this->container) extends RateLimiter {
            public bool $attempted = false;

            public function attempt(
                AdmissionPolicy $policy,
                Closure $callback,
                UnitEnum|string|null $limiterName = null,
            ): mixed {
                $this->attempted = true;

                throw new Exception('Unable to connect to Redis.');
            }
        });

        $log = $this->reportAndReadErrorLog(new Exception('Something in the app went wrong.'), $handler);
        $this->assertStringContainsString('Unable to connect to Redis.', $log);

        $this->assertTrue($limiter->attempted);
        $this->assertCount(1, $reported);
        $this->assertSame('Something in the app went wrong.', $reported[0]->getMessage());
    }

    public function testItCanRateLimitExceptions(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return Limit::perMinute(7);
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);
        $this->container->instance(RateLimiter::class, $limiter = new class($this->container) extends RateLimiter {
            public int $attempted = 0;

            public function attempt(
                AdmissionPolicy $policy,
                Closure $callback,
                UnitEnum|string|null $limiterName = null,
            ): mixed {
                ++$this->attempted;

                return $this->store()->attempt($policy, $callback, $limiterName);
            }
        });
        CarbonImmutable::setTestNow(CarbonImmutable::today());

        for ($i = 0; $i < 100; ++$i) {
            $handler->report(new Exception('Something in the app went wrong.'));
        }

        $this->assertSame(100, $limiter->attempted);
        $this->assertCount(7, $reported);
        $this->assertSame('Something in the app went wrong.', $reported[0]->getMessage());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());

        for ($i = 0; $i < 100; ++$i) {
            $handler->report(new Exception('Something in the app went wrong.'));
        }

        $this->assertSame(200, $limiter->attempted);
        $this->assertCount(14, $reported);
        $this->assertSame('Something in the app went wrong.', $reported[0]->getMessage());
    }

    public function testRateLimitExpiresOnBoundary(): void
    {
        $handler = new class($this->container) extends Handler {
            protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
            {
                return Limit::perMinute(1);
            }
        };
        $reported = [];
        $handler->reportable(static function (Throwable $e) use (&$reported): void {
            $reported[] = $e;
        }, skipDefaultLog: true);
        $this->container->instance(RateLimiter::class, $limiter = new class($this->container) extends RateLimiter {
            public int $attempted = 0;

            public function attempt(
                AdmissionPolicy $policy,
                Closure $callback,
                UnitEnum|string|null $limiterName = null,
            ): mixed {
                ++$this->attempted;

                return $this->store()->attempt($policy, $callback, $limiterName);
            }
        });

        CarbonImmutable::setTestNow('2000-01-01 00:00:00.000');
        $handler->report(new Exception('Something in the app went wrong 1.'));
        CarbonImmutable::setTestNow('2000-01-01 00:00:59.999');
        $handler->report(new Exception('Something in the app went wrong 1.'));

        $this->assertSame(2, $limiter->attempted);
        $this->assertCount(1, $reported);
        $this->assertSame('Something in the app went wrong 1.', $reported[0]->getMessage());

        CarbonImmutable::setTestNow('2000-01-01 00:01:00.000');
        $handler->report(new Exception('Something in the app went wrong 2.'));
        CarbonImmutable::setTestNow('2000-01-01 00:01:59.999');
        $handler->report(new Exception('Something in the app went wrong 2.'));

        $this->assertSame(4, $limiter->attempted);
        $this->assertCount(2, $reported);
        $this->assertSame('Something in the app went wrong 2.', $reported[1]->getMessage());
    }

    public function testValidateFailed(): void
    {
        $this->requestDouble->expects('expectsJson')->returns(false);
        $this->requestDouble->allows('input')->with(Argument::none())->returns(['foo' => 'bar']);
        $this->requestDouble->allows('input')->with('_error_bag')->returns('default');

        $session = Double::for(Store::class)->strict();
        $session->allows('get')->with('errors', Argument::type(ViewErrorBag::class))->returns(new MessageBag(['error' => 'My custom validation exception']));
        $session->expects('flash')->with('errors', Argument::type(ViewErrorBag::class));
        $session->expects('flashInput')->with(['foo' => 'bar']);
        CoroutineContext::set(Store::CONTEXT_KEY, $session);
        $this->container->instance(SessionContract::class, $session);

        $redirectTo = 'http://localhost/redirectTo';
        $redirector = Double::for(Redirector::class)->strict();
        $redirect = new RedirectResponse($redirectTo);
        $redirect->setSession($session);
        $redirector->expects('to')
            ->with('redirectTo', 302, [], null)
            ->returns($redirect);
        $this->container->instance('redirect', $redirector);

        $validator = Double::for(Validator::class)->strict();
        $validator->allows('errors')->returns(new MessageBag(['error' => 'My custom validation exception']));

        $validationException = new ValidationException($validator);
        $validationException->redirectTo = 'redirectTo';

        $response = $this->handler->render($this->request, $validationException);

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($redirectTo, $response->headers->get('Location'));
    }

    public function testModelNotFoundReturns404WithoutReporting(): void
    {
        $this->requestDouble->expects('expectsJson')->returns(true);
        $this->config->set('app.debug', true);

        $response = $this->handler->render($this->request, $exception = (new ModelNotFoundException)->setModel('foo'));

        $this->assertEquals(404, $response->getStatusCode());
        $this->assertStringContainsString('"message": "No query results for model [foo]."', $response->getContent());

        $logger = Double::for(LoggerInterface::class)->strict();
        $this->container->instance(LoggerInterface::class, $logger);
        $logger->expects('log')->never();
        $logger->expects('error')->never();

        $this->handler->report($exception);
    }

    public function testAfterResponseCallbacks(): void
    {
        $this->handler->afterResponse(function (SymfonyResponse $response): void {
            $response->headers->set('X-After-Error', 'true');
        });
        $this->requestDouble->expects('expectsJson')->returns(true);

        $response = $this->handler->render($this->request, new Exception('Test exception'));

        $this->assertTrue($response->headers->has('X-After-Error'));
        $this->assertSame('true', $response->headers->get('X-After-Error'));
    }

    public function testBeforeRespondingObservesThePreparedResponseBeforeFinalCustomization(): void
    {
        $original = new SymfonyResponse('', 404);
        $prepared = new SymfonyResponse('', 403);
        $final = new SymfonyResponse('', 401);
        $exception = new HttpResponseException($original);
        $calls = [];

        $this->handler->afterResponse(function (SymfonyResponse $response) use ($original, $prepared, &$calls): SymfonyResponse {
            $this->assertSame($original, $response);
            $calls[] = 'afterResponse';

            return $prepared;
        });

        (new ExceptionsConfiguration($this->handler))->beforeResponding(
            function (SymfonyResponse $response, Throwable $error, Request $request) use ($prepared, $exception, &$calls): SymfonyResponse {
                $this->assertSame($prepared, $response);
                $this->assertSame($exception, $error);
                $this->assertSame($this->request, $request);
                $calls[] = 'beforeResponding';

                return new SymfonyResponse('', 500);
            }
        );

        $this->handler->respondUsing(function (SymfonyResponse $response) use ($prepared, $final, &$calls): SymfonyResponse {
            $this->assertSame($prepared, $response);
            $calls[] = 'respondUsing';

            return $final;
        });

        $this->assertSame($final, $this->handler->render($this->request, $exception));
        $this->assertSame(['afterResponse', 'beforeResponding', 'respondUsing'], $calls);
    }

    protected function getConfig(array $config = []): Repository
    {
        return new Repository(array_merge([
            'app' => [
                'debug' => false,
                'url' => 'http://localhost',
            ],
            'rate-limiter' => [
                'default' => 'worker-array',
                'stores' => [
                    'worker-array' => ['driver' => 'worker-array'],
                ],
                'prefix' => 'foundation-exceptions-test',
            ],
            'view' => ['config' => ['view_path' => 'view_path']],
        ], $config));
    }
}

class CustomException extends Exception
{
}

class ResponsableException extends Exception implements Responsable
{
    public function toResponse(Request $request): SymfonyResponse
    {
        return response()->json(['response' => 'My responsable exception response']);
    }
}

class ReportableException extends Exception
{
    public function report(ReportingService $reportingService): void
    {
        $reportingService->send($this->getMessage());
    }
}

class UnReportableException extends Exception
{
    public function report(): false
    {
        return false;
    }
}

class RenderableException extends Exception
{
    public function render($request)
    {
        return response()->json(['response' => 'My renderable exception response']);
    }
}

class ContextProvidingException extends Exception
{
    public function context()
    {
        return [
            'foo' => 'bar',
        ];
    }
}

class LoggerSpy implements LoggerInterface
{
    use LoggerTrait;

    public array $logs = [];

    /**
     * Record the log call.
     */
    public function log(mixed $level, Stringable|string $message, array $context = []): void
    {
        $this->logs[] = [
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];
    }
}

class FakeErrorViewFactory implements ViewFactory
{
    /**
     * Create a factory that knows the given views.
     */
    public function __construct(protected array $views = [], protected ?Exception $makeThrows = null)
    {
    }

    /**
     * Determine if the given view exists.
     */
    public function exists(string $view): bool
    {
        return in_array($view, $this->views, true);
    }

    /**
     * Fail to render the given view file.
     */
    public function file(string $path, Arrayable|array $data = [], array $mergeData = []): View
    {
        throw new LogicException("View file [{$path}] cannot be rendered.");
    }

    /**
     * Fail to render the given view.
     */
    public function make(string $view, Arrayable|array $data = [], array $mergeData = []): View
    {
        throw $this->makeThrows ?? new LogicException("View [{$view}] cannot be rendered.");
    }

    /**
     * Fail to render the first existing view.
     */
    public function first(array $views, Arrayable|array $data = [], array $mergeData = []): View
    {
        throw new LogicException('Views cannot be rendered.');
    }

    /**
     * Ignore conditional rendering.
     */
    public function renderWhen(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string
    {
        return '';
    }

    /**
     * Ignore negated conditional rendering.
     */
    public function renderUnless(bool $condition, string $view, Arrayable|array $data = [], array $mergeData = []): string
    {
        return '';
    }

    /**
     * Ignore loop rendering.
     */
    public function renderEach(string $view, array $data, string $iterator, string $empty = 'raw|'): string
    {
        return '';
    }

    /**
     * Ignore shared data.
     */
    public function share(array|string $key, mixed $value = null): mixed
    {
        return null;
    }

    /**
     * Return default shared data.
     */
    public function shared(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    /**
     * Return no shared data.
     */
    public function getShared(): array
    {
        return [];
    }

    /**
     * Ignore the view composer.
     */
    public function composer(array|string $views, Closure|string $callback): array
    {
        return [];
    }

    /**
     * Ignore batch view composers.
     */
    public function composers(array $composers): array
    {
        return [];
    }

    /**
     * Ignore the view creator.
     */
    public function creator(array|string $views, Closure|string $callback): array
    {
        return [];
    }

    /**
     * Ignore added view locations.
     */
    public function addLocation(string $location): void
    {
    }

    /**
     * Ignore prepended view locations.
     */
    public function prependLocation(string $location): void
    {
    }

    /**
     * Ignore the namespace hints.
     */
    public function addNamespace(string $namespace, array|string $hints): static
    {
        return $this;
    }

    /**
     * Ignore prepended namespace hints.
     */
    public function prependNamespace(string $namespace, array|string $hints): static
    {
        return $this;
    }

    /**
     * Ignore the replacement namespace hints.
     */
    public function replaceNamespace(string $namespace, array|string $hints): static
    {
        return $this;
    }

    /**
     * Ignore registered view extensions.
     */
    public function addExtension(string $extension, string $engine, ?Closure $resolver = null): void
    {
    }

    /**
     * Ignore finder cache flushes.
     */
    public function flushFinderCache(): void
    {
    }
}

class CustomReporter
{
    public function __construct(private ReportingService $service)
    {
    }

    public function __invoke(CustomException $e): false
    {
        $this->service->send($e->getMessage());

        return false;
    }
}

class CustomRenderer
{
    public function __invoke(CustomException $e, $request)
    {
        return response()->json(['response' => 'The CustomRenderer response']);
    }
}

class StopRetriesForRuntimeExceptions
{
    public function __invoke(Throwable $exception): bool
    {
        return $exception::class === RuntimeException::class;
    }
}

interface RetryTerminalFailure
{
}

interface RetrySecondaryTerminalFailure
{
}

class RetryTerminalRuntimeException extends RuntimeException implements RetryTerminalFailure
{
}

class RetryTerminalInvalidArgumentException extends InvalidArgumentException implements RetrySecondaryTerminalFailure
{
}

interface ReportingService
{
    public function send($message);
}
