<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Http;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Container\Attributes\CurrentUser;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Events\Terminating;
use Hypervel\Foundation\Http\Events\RequestHandled;
use Hypervel\Foundation\Http\Kernel;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Routing\Router;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function Hypervel\Coroutine\parallel;
use function sprintf;
use function usleep;

class KernelTest extends TestCase
{
    use VerifiesDoubles;

    public function testGetMiddlewareGroups(): void
    {
        $kernel = $this->getKernel();

        $this->assertSame([], $kernel->getMiddlewareGroups());
    }

    public function testGetMiddlewareAliases(): void
    {
        $kernel = $this->getKernel();

        $this->assertSame([], $kernel->getMiddlewareAliases());
    }

    public function testGetMiddlewarePriority(): void
    {
        $kernel = $this->getKernel();

        $this->assertEquals([
            \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Hypervel\Cookie\Middleware\EncryptCookies::class,
            \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Hypervel\Session\Middleware\StartSession::class,
            \Hypervel\View\Middleware\ShareErrorsFromSession::class,
            \Hypervel\Auth\Middleware\UseGuard::class,
            \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Hypervel\Routing\Middleware\ThrottleRequests::class,
            \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Hypervel\Routing\Middleware\SubstituteBindings::class,
            \Hypervel\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfter(): void
    {
        $kernel = $this->getKernel();

        $kernel->addToMiddlewarePriorityAfter(
            [
                \Hypervel\Cookie\Middleware\EncryptCookies::class,
                \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            ],
            \Hypervel\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Hypervel\Cookie\Middleware\EncryptCookies::class,
            \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Hypervel\Session\Middleware\StartSession::class,
            \Hypervel\View\Middleware\ShareErrorsFromSession::class,
            \Hypervel\Auth\Middleware\UseGuard::class,
            \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Hypervel\Routing\Middleware\ValidateSignature::class,
            \Hypervel\Routing\Middleware\ThrottleRequests::class,
            \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Hypervel\Routing\Middleware\SubstituteBindings::class,
            \Hypervel\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterFirstMiddleware(): void
    {
        $kernel = $this->getKernel();

        $kernel->addToMiddlewarePriorityAfter(
            \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Hypervel\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Hypervel\Routing\Middleware\ValidateSignature::class,
            \Hypervel\Cookie\Middleware\EncryptCookies::class,
            \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Hypervel\Session\Middleware\StartSession::class,
            \Hypervel\View\Middleware\ShareErrorsFromSession::class,
            \Hypervel\Auth\Middleware\UseGuard::class,
            \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Hypervel\Routing\Middleware\ThrottleRequests::class,
            \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Hypervel\Routing\Middleware\SubstituteBindings::class,
            \Hypervel\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterAdjacentMiddleware(): void
    {
        $kernel = $this->getKernel();

        $kernel->addToMiddlewarePriorityAfter(
            [
                \Hypervel\Cookie\Middleware\EncryptCookies::class,
                \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            ],
            \Hypervel\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Hypervel\Cookie\Middleware\EncryptCookies::class,
            \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Hypervel\Routing\Middleware\ValidateSignature::class,
            \Hypervel\Session\Middleware\StartSession::class,
            \Hypervel\View\Middleware\ShareErrorsFromSession::class,
            \Hypervel\Auth\Middleware\UseGuard::class,
            \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Hypervel\Routing\Middleware\ThrottleRequests::class,
            \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Hypervel\Routing\Middleware\SubstituteBindings::class,
            \Hypervel\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityBefore(): void
    {
        $kernel = $this->getKernel();

        $kernel->addToMiddlewarePriorityBefore(
            [
                \Hypervel\Cookie\Middleware\EncryptCookies::class,
                \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            ],
            \Hypervel\Routing\Middleware\ValidateSignature::class,
        );

        $this->assertEquals([
            \Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
            \Hypervel\Routing\Middleware\ValidateSignature::class,
            \Hypervel\Cookie\Middleware\EncryptCookies::class,
            \Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Hypervel\Session\Middleware\StartSession::class,
            \Hypervel\View\Middleware\ShareErrorsFromSession::class,
            \Hypervel\Auth\Middleware\UseGuard::class,
            \Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            \Hypervel\Routing\Middleware\ThrottleRequests::class,
            \Hypervel\Contracts\Session\Middleware\AuthenticatesSessions::class,
            \Hypervel\Routing\Middleware\SubstituteBindings::class,
            \Hypervel\Auth\Middleware\Authorize::class,
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterWithSingleMiddleware(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
            'middleware_c',
        ]);

        $kernel->addToMiddlewarePriorityAfter('middleware_b', 'new_middleware');

        $this->assertSame([
            'middleware_a',
            'middleware_b',
            'new_middleware',
            'middleware_c',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterWhenExistingNotFound(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
        ]);

        // When target middleware not found, should append to end
        $kernel->addToMiddlewarePriorityAfter('non_existent', 'new_middleware');

        $this->assertSame([
            'middleware_a',
            'middleware_b',
            'new_middleware',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterDoesNotAddDuplicates(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
            'middleware_c',
        ]);

        $kernel->addToMiddlewarePriorityAfter('middleware_a', 'middleware_b');

        // middleware_b already exists, should not be added again
        $this->assertSame([
            'middleware_a',
            'middleware_b',
            'middleware_c',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityBeforeWithSingleMiddleware(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
            'middleware_c',
        ]);

        $kernel->addToMiddlewarePriorityBefore('middleware_b', 'new_middleware');

        $this->assertSame([
            'middleware_a',
            'new_middleware',
            'middleware_b',
            'middleware_c',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityBeforeWhenExistingNotFound(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
        ]);

        // When target middleware not found, appends to end (same as After behavior)
        // This matches Laravel's behavior - if target doesn't exist, append is the safe fallback
        $kernel->addToMiddlewarePriorityBefore('non_existent', 'new_middleware');

        $this->assertSame([
            'middleware_a',
            'middleware_b',
            'new_middleware',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityBeforeDoesNotAddDuplicates(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
            'middleware_c',
        ]);

        $kernel->addToMiddlewarePriorityBefore('middleware_c', 'middleware_a');

        // middleware_a already exists, should not be added again
        $this->assertSame([
            'middleware_a',
            'middleware_b',
            'middleware_c',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityBeforeAtBeginning(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
        ]);

        $kernel->addToMiddlewarePriorityBefore('middleware_a', 'new_middleware');

        $this->assertSame([
            'new_middleware',
            'middleware_a',
            'middleware_b',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityAfterAtEnd(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority([
            'middleware_a',
            'middleware_b',
        ]);

        $kernel->addToMiddlewarePriorityAfter('middleware_b', 'new_middleware');

        $this->assertSame([
            'middleware_a',
            'middleware_b',
            'new_middleware',
        ], $kernel->getMiddlewarePriority());
    }

    public function testAddToMiddlewarePriorityReturnsSelf(): void
    {
        $kernel = $this->getKernel();
        $kernel->setMiddlewarePriority(['middleware_a']);

        $result = $kernel->addToMiddlewarePriorityAfter('middleware_a', 'new_middleware');
        $this->assertSame($kernel, $result);

        $result = $kernel->addToMiddlewarePriorityBefore('middleware_a', 'another_middleware');
        $this->assertSame($kernel, $result);
    }

    public function testItTriggersTerminatingEvent(): void
    {
        $called = [];
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, new Router($events, $app));
        $app->instance('terminating-middleware', new class($called) {
            public function __construct(private &$called)
            {
            }

            public function handle($request, $next)
            {
                return $next($request);
            }

            public function terminate($request, $response): void
            {
                $this->called[] = 'terminating middleware';
            }
        });
        $kernel->setGlobalMiddleware([
            'terminating-middleware',
        ]);
        $events->listen(function (Terminating $terminating) use (&$called) {
            $called[] = 'terminating event';
        });
        $app->terminating(function () use (&$called) {
            $called[] = 'terminating callback';
        });

        $kernel->terminate(new Request, new Response);

        $this->assertSame([
            'terminating event',
            'terminating middleware',
            'terminating callback',
        ], $called);
    }

    public function testItTerminatesTerminableMiddlewareOnEveryRequest(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, new Router($events, $app));

        $terminable = new class {
            public int $terminated = 0;

            public function terminate(Request $request, Response $response): void
            {
                ++$this->terminated;
            }
        };

        $nonTerminable = new class {
            public int $resolved = 0;
        };

        $app->instance('terminable-middleware', $terminable);
        $app->bind('non-terminable-middleware', function () use ($nonTerminable) {
            ++$nonTerminable->resolved;

            return $nonTerminable;
        });

        $kernel->setGlobalMiddleware([
            'terminable-middleware',
            'non-terminable-middleware',
        ]);

        $kernel->terminate(new Request, new Response);
        $kernel->terminate(new Request, new Response);
        $kernel->terminate(new Request, new Response);

        $this->assertSame(3, $terminable->terminated);

        // The terminability answer is memoized for the worker lifetime, so a
        // middleware without terminate() is resolved once and skipped after.
        $this->assertSame(1, $nonTerminable->resolved);
    }

    public function testTerminableMiddlewareWithParametersIsResolvedByItsNameOnEveryRequest(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, new Router($events, $app));

        $terminable = fn (): object => new class {
            public int $terminated = 0;

            public function terminate(Request $request, Response $response): void
            {
                ++$this->terminated;
            }
        };

        $app->instance('terminable-middleware', $first = $terminable());
        $kernel->setGlobalMiddleware(['terminable-middleware:admin,editor']);

        $kernel->terminate(new Request, new Response);
        $kernel->terminate(new Request, new Response);

        $app->instance('terminable-middleware', $second = $terminable());

        $kernel->terminate(new Request, new Response);

        $this->assertSame(2, $first->terminated);
        $this->assertSame(1, $second->terminated);
    }

    public function testItDoesNotResolveMiddlewareWithoutTerminateMethodWhenTerminating(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, new Router($events, $app));
        $resolved = 0;
        $app->afterResolving(KernelTestMiddlewareWithoutTerminate::class, function () use (&$resolved): void {
            ++$resolved;
        });
        $kernel->setGlobalMiddleware([
            KernelTestMiddlewareWithoutTerminate::class,
            KernelTestTerminableMiddleware::class,
        ]);

        KernelTestTerminableMiddleware::$terminated = 0;

        $kernel->terminate(new Request, new Response);

        $this->assertSame(0, $resolved);
        $this->assertSame(1, KernelTestTerminableMiddleware::$terminated);
    }

    public function testItTerminatesMiddlewareBoundToTerminableImplementation(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, new Router($events, $app));
        $app->bind(KernelTestMiddlewareWithoutTerminate::class, KernelTestTerminableMiddleware::class);
        $kernel->setGlobalMiddleware([
            KernelTestMiddlewareWithoutTerminate::class,
        ]);

        KernelTestTerminableMiddleware::$terminated = 0;

        $kernel->terminate(new Request, new Response);

        $this->assertSame(1, KernelTestTerminableMiddleware::$terminated);
    }

    public function testItTerminatesExtendedMiddlewareAfterAnEarlierRequestNeverReachedIt(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, new Router($events, $app));
        $app->extend(KernelTestMiddlewareWithoutTerminate::class, fn (): object => new KernelTestTerminableMiddleware);
        $kernel->setGlobalMiddleware([
            KernelTestMiddlewareWithoutTerminate::class,
        ]);

        KernelTestTerminableMiddleware::$terminated = 0;

        $kernel->terminate(new Request, new Response);

        // The next request reaches the middleware, so the pipeline resolves it.
        $app->make(KernelTestMiddlewareWithoutTerminate::class);
        $kernel->terminate(new Request, new Response);

        $this->assertSame(1, KernelTestTerminableMiddleware::$terminated);
    }

    public function testItDoesNotRebuildScopedMiddlewareForRequestsThatNeverReachedIt(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('auth', $auth = new class {
            public ?stdClass $user = null;

            public function userResolver(): Closure
            {
                return fn (): ?stdClass => $this->user;
            }
        });
        $kernel = new Kernel($app, new Router($events, $app));
        $app->extend(KernelTestUserMiddleware::class, fn (): object => new KernelTestTerminableMiddleware);
        $kernel->setGlobalMiddleware([KernelTestUserMiddleware::class]);

        KernelTestTerminableMiddleware::$terminated = 0;

        foreach ([new stdClass, null, new stdClass] as $user) {
            parallel([function () use ($app, $auth, $kernel, $user): void {
                $auth->user = $user;

                // Guests are rejected before the pipeline resolves the middleware.
                if ($user !== null) {
                    $app->make(KernelTestUserMiddleware::class);
                }

                $kernel->terminate(new Request, new Response);
            }]);
        }

        $this->assertSame(2, KernelTestTerminableMiddleware::$terminated);
    }

    public function testHandleReportsAndRendersRouterFailures(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->bootstrapWith([]);
        $failure = new RuntimeException('stream failed');
        $request = Request::create('/');
        $replacement = new Response('replacement', 500);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($failure), []);
        $handler->expects('render')->with(Argument::same($request), Argument::same($failure))->returns($replacement);
        $app->instance(ExceptionHandler::class, $handler);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->throws($failure);
        $kernel = new Kernel($app, $router);

        $this->assertSame($replacement, $kernel->handle($request));
    }

    public function testHandleRetainsTheRouterFailureWhenExceptionReportingFails(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->bootstrapWith([]);
        $original = new RuntimeException('router failed');
        $reportingFailure = new RuntimeException('reporting failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($original), [])->throws($reportingFailure);
        $handler->expects('render')->never();
        $app->instance(ExceptionHandler::class, $handler);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->throws($original);
        $kernel = new Kernel($app, $router);

        try {
            $kernel->handle(Request::create('/'));
            $this->fail('Expected exception reporting to fail.');
        } catch (RuntimeException $caught) {
            $this->assertSame($reportingFailure, $caught);
            $this->assertSame($original, $caught->getPrevious());
        }
    }

    public function testHandlePreservesRouterCancellationWithoutReportingOrDispatchingTheHandledEvent(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->bootstrapWith([]);
        $cancellation = new CanceledException('canceled');
        $handled = false;
        $events->listen(RequestHandled::class, function () use (&$handled): void {
            $handled = true;
        });
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->never();
        $handler->expects('render')->never();
        $app->instance(ExceptionHandler::class, $handler);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->throws($cancellation);
        $kernel = new Kernel($app, $router);

        try {
            $kernel->handle(Request::create('/'));
            $this->fail('Expected request handling to preserve cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertFalse($handled);
    }

    public function testHandlePreservesCancellationFromTheHandledEventWithoutReporting(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->bootstrapWith([]);
        $cancellation = new CanceledException('canceled');
        $events->listen(RequestHandled::class, fn () => throw $cancellation);
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->never();
        $handler->expects('render')->never();
        $app->instance(ExceptionHandler::class, $handler);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);
        $kernel = new Kernel($app, $router);

        try {
            $kernel->handle(Request::create('/'));
            $this->fail('Expected the handled event to preserve cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testTerminationIsExhaustiveAndPreservesTheFirstFailure(): void
    {
        $called = [];
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);
        $kernel = new Kernel($app, $router);
        $request = Request::create('/');
        $response = $kernel->handle($request);
        $eventFailure = new RuntimeException('event failed');
        $middlewareFailure = new RuntimeException('middleware failed');
        $applicationFailure = new RuntimeException('application failed');
        $durationFailure = new RuntimeException('duration failed');

        $events->listen(function (Terminating $event) use (&$called, $eventFailure): void {
            $called[] = 'event';

            throw $eventFailure;
        });
        $app->instance('first-middleware', new class($called, $middlewareFailure) {
            public function __construct(private &$called, private RuntimeException $failure)
            {
            }

            public function terminate(Request $request, Response $response): void
            {
                $this->called[] = 'first middleware';

                throw $this->failure;
            }
        });
        $app->instance('second-middleware', new class($called) {
            public function __construct(private &$called)
            {
            }

            public function terminate(Request $request, Response $response): void
            {
                $this->called[] = 'second middleware';
            }
        });
        $kernel->setGlobalMiddleware(['first-middleware', 'second-middleware']);
        $app->terminating(function () use (&$called, $applicationFailure): void {
            $called[] = 'first application';

            throw $applicationFailure;
        });
        $app->terminating(function () use (&$called): void {
            $called[] = 'second application';
        });
        $kernel->whenRequestLifecycleIsLongerThan(-1, function () use (&$called, $durationFailure): void {
            $called[] = 'first duration';

            throw $durationFailure;
        });
        $kernel->whenRequestLifecycleIsLongerThan(-1, function () use (&$called): void {
            $called[] = 'second duration';
        });

        try {
            $kernel->terminate($request, $response);
            $this->fail('Expected the first termination failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($eventFailure, $exception);
        }

        $this->assertSame([
            'event',
            'first middleware',
            'second middleware',
            'first application',
            'second application',
            'first duration',
            'second duration',
        ], $called);
        $this->assertNull($kernel->requestStartedAt());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminationCancellationStopsLaterStagesAndClearsTheRequestStartTime(bool $throwingCleanup): void
    {
        $called = [];
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);
        $kernel = new Kernel($app, $router);
        $request = Request::create('/');
        $response = $kernel->handle($request);
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;

        $events->listen(function (Terminating $event) use (&$called, $cancellation): void {
            $called[] = 'event';

            throw $cancellation;
        });
        $app->instance('terminating-middleware', new class($called) {
            public function __construct(private array &$called)
            {
            }

            public function terminate(Request $request, Response $response): void
            {
                $this->called[] = 'middleware';
            }
        });
        $kernel->setGlobalMiddleware(['terminating-middleware']);
        $app->terminating(function () use (&$called): void {
            $called[] = 'application';
        });
        $kernel->whenRequestLifecycleIsLongerThan(-1, function () use (&$called): void {
            $called[] = 'duration';
        });

        try {
            $kernel->terminate($request, $response);
            $this->fail('Expected request termination to preserve cancellation.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(['event'], $called);
        $this->assertNull($kernel->requestStartedAt());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testMiddlewareCancellationSupersedesAnEarlierOrdinaryTerminationFailure(bool $throwingCleanup): void
    {
        $called = [];
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);
        $kernel = new Kernel($app, $router);
        $request = Request::create('/');
        $response = $kernel->handle($request);
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;

        $events->listen(function (Terminating $event) use (&$called): void {
            $called[] = 'event';

            throw new RuntimeException('event failed');
        });
        $app->instance('cancelling-middleware', new class($called, $cancellation) {
            public function __construct(private array &$called, private Throwable $cancellation)
            {
            }

            public function terminate(Request $request, Response $response): void
            {
                $this->called[] = 'cancelling middleware';

                throw $this->cancellation;
            }
        });
        $app->instance('later-middleware', new class($called) {
            public function __construct(private array &$called)
            {
            }

            public function terminate(Request $request, Response $response): void
            {
                $this->called[] = 'later middleware';
            }
        });
        $kernel->setGlobalMiddleware(['cancelling-middleware', 'later-middleware']);
        $app->terminating(function () use (&$called): void {
            $called[] = 'application';
        });

        try {
            $kernel->terminate($request, $response);
            $this->fail('Expected middleware cancellation to supersede the earlier failure.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(['event', 'cancelling middleware'], $called);
        $this->assertNull($kernel->requestStartedAt());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDurationHandlerCancellationSupersedesAnEarlierOrdinaryTerminationFailure(bool $throwingCleanup): void
    {
        $called = [];
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);
        $kernel = new Kernel($app, $router);
        $request = Request::create('/');
        $response = $kernel->handle($request);
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;

        $events->listen(function (Terminating $event) use (&$called): void {
            $called[] = 'event';

            throw new RuntimeException('event failed');
        });
        $kernel->whenRequestLifecycleIsLongerThan(-1, function () use (&$called, $cancellation): void {
            $called[] = 'cancelling duration';

            throw $cancellation;
        });
        $kernel->whenRequestLifecycleIsLongerThan(-1, function () use (&$called): void {
            $called[] = 'later duration';
        });

        try {
            $kernel->terminate($request, $response);
            $this->fail('Expected duration handler cancellation to supersede the earlier failure.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(['event', 'cancelling duration'], $called);
        $this->assertNull($kernel->requestStartedAt());
    }

    public function testDurationHandlerReceivesConvertedImmutableStartTimeFromContext(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'America/New_York']]));
        $app->bootstrapWith([]);

        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);

        $kernel = new Kernel($app, $router);
        $request = Request::create('/');
        $transportStartedAt = $request->startedAt();
        $captured = null;
        CarbonImmutable::setTestNow('2026-07-23 12:34:56 UTC');

        $kernel->whenRequestLifecycleIsLongerThan(-1, function (CarbonImmutable $startedAt) use ($kernel, &$captured): void {
            $captured = $startedAt;

            $this->assertSame(CarbonImmutable::class, $startedAt::class);
            $this->assertSame('America/New_York', $startedAt->timezoneName);
            $this->assertSame($startedAt, $kernel->requestStartedAt());
        });

        $response = $kernel->handle($request);
        $original = $kernel->requestStartedAt();
        $kernel->terminate($request, $response);

        $this->assertNotSame($original, $captured);
        $this->assertSame($original?->getTimestamp(), $captured?->getTimestamp());
        $this->assertNull($kernel->requestStartedAt());
        $this->assertTrue($transportStartedAt->equalTo($request->startedAt()));
    }

    public function testProductionRequestStartTimeIsMaterializedLazily(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);

        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->returns(new Response);

        $kernel = new class($app, $router) extends Kernel {
            public function rawRequestStartedAt(): mixed
            {
                return CoroutineContext::get(self::REQUEST_STARTED_AT_CONTEXT_KEY);
            }
        };
        $request = Request::create('/');
        $response = $kernel->handle($request);

        $this->assertIsFloat($kernel->rawRequestStartedAt());

        $startedAt = $kernel->requestStartedAt();

        $this->assertInstanceOf(CarbonImmutable::class, $startedAt);
        $this->assertSame($startedAt, $kernel->rawRequestStartedAt());
        $this->assertSame($startedAt, $kernel->requestStartedAt());

        $kernel->terminate($request, $response);

        $this->assertNull($kernel->rawRequestStartedAt());
    }

    public function testGlobalMiddlewarePipelineIsReusedWithoutCachingMiddlewareInstances(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->bootstrapWith([]);
        $resolutions = 0;
        $app->bind('test-middleware', function () use (&$resolutions): object {
            ++$resolutions;

            return new class {
                public function handle(Request $request, Closure $next): Response
                {
                    return $next($request);
                }
            };
        });
        $router = Double::for(Router::class)->strict();
        $router->expects('dispatch')->times(2)->returns(new Response);
        $kernel = new class($app, $router) extends Kernel {
            public function reusablePipeline(): ?Closure
            {
                return $this->middlewarePipeline;
            }
        };
        $kernel->setGlobalMiddleware(['test-middleware']);

        $kernel->handle(Request::create('/first'));
        $pipeline = $kernel->reusablePipeline();

        $this->assertNotNull($pipeline);

        $kernel->handle(Request::create('/second'));

        $this->assertSame($pipeline, $kernel->reusablePipeline());
        $this->assertSame(2, $resolutions);
    }

    public function testSetApplicationClearsApplicationSpecificMiddlewareCaches(): void
    {
        $kernel = new class(new Application, Double::for(Router::class)->strict()) extends Kernel {
            public function primeMiddlewareCaches(): void
            {
                $this->terminableMiddleware = ['test-middleware' => false];
                $this->middlewarePipelineStack = ['test-middleware'];
                $this->middlewarePipeline = static fn (): null => null;
            }

            public function middlewareCaches(): array
            {
                return [
                    $this->terminableMiddleware,
                    $this->middlewarePipelineStack,
                    $this->middlewarePipeline,
                ];
            }
        };
        $application = new Application;
        $kernel->primeMiddlewareCaches();

        $this->assertSame($kernel, $kernel->setApplication($application));
        $this->assertSame($application, $kernel->getApplication());
        $this->assertSame([[], [], null], $kernel->middlewareCaches());
    }

    public function testRequestStartedAtIsIsolatedBetweenConcurrentCoroutines(): void
    {
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $app->instance('config', new Repository(['app' => ['timezone' => 'UTC']]));
        $app->bootstrapWith([]);

        $router = Double::for(Router::class)->strict();
        $router->allows('dispatch')->returns(new Response);

        $kernel = new Kernel($app, $router);

        $captured = [];
        $kernel->whenRequestLifecycleIsLongerThan(0, function (CarbonImmutable $startedAt, Request $request) use (&$captured): void {
            $captured[$request->headers->get('X-Coroutine')] = $startedAt;
        });

        parallel([
            function () use ($kernel) {
                $request = Request::create('/');
                $request->headers->set('X-Coroutine', 'A');
                $response = $kernel->handle($request);
                usleep(20000);
                $kernel->terminate($request, $response);
            },
            function () use ($kernel) {
                usleep(10000);
                $request = Request::create('/');
                $request->headers->set('X-Coroutine', 'B');
                $response = $kernel->handle($request);
                usleep(20000);
                $kernel->terminate($request, $response);
            },
        ]);

        $this->assertArrayHasKey('A', $captured, 'Coroutine A duration handler did not fire — its requestStartedAt was wiped by coroutine B.');
        $this->assertArrayHasKey('B', $captured, 'Coroutine B duration handler did not fire — its requestStartedAt was wiped by coroutine A.');

        $this->assertTrue(
            $captured['A']->lt($captured['B']),
            sprintf(
                'requestStartedAt leaked between coroutines: A captured %s, B captured %s (expected A < B because A started first).',
                $captured['A']->toIso8601String(),
                $captured['B']->toIso8601String()
            )
        );
    }

    protected function getKernel(): Kernel
    {
        return new Kernel(
            new Application,
            Double::for(Router::class)->strict(),
        );
    }
}

class KernelTestMiddlewareWithoutTerminate
{
    public function handle(Request $request, Closure $next): mixed
    {
        return $next($request);
    }
}

class KernelTestUserMiddleware
{
    public function __construct(#[CurrentUser] public stdClass $user)
    {
    }

    public function handle(Request $request, Closure $next): mixed
    {
        return $next($request);
    }
}

class KernelTestTerminableMiddleware
{
    public static int $terminated = 0;

    public function handle(Request $request, Closure $next): mixed
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        ++static::$terminated;
    }
}
