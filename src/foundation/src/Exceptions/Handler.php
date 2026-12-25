<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Exceptions;

use Closure;
use Exception;
use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Console\View\Components\BulletList;
use Hypervel\Console\View\Components\Error;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Debug\ShouldntReport;
use Hypervel\Contracts\Foundation\ExceptionRenderer;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\RecordNotFoundException;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Foundation\Exceptions\Renderer\Renderer;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\Exceptions\OriginMismatchException;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\RateLimiter\AdmissionPolicy;
use Hypervel\RateLimiter\Limit;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\RateLimiter\Unlimited;
use Hypervel\Routing\Exceptions\BackedEnumCaseNotFoundException;
use Hypervel\Routing\Router;
use Hypervel\Session\Store;
use Hypervel\Session\TokenMismatchException;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Lottery;
use Hypervel\Support\Reflector;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\ReflectsClosures;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Validation\ValidationException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionType;
use ReflectionUnionType;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer as SymfonyHtmlErrorRenderer;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use WeakMap;

use function array_all;
use function array_any;
use function array_filter;
use function array_merge;
use function array_replace;
use function array_unique;
use function array_values;
use function call_user_func;
use function is_a;
use function is_array;
use function is_callable;
use function is_null;
use function is_string;
use function method_exists;
use function str_contains;
use function substr;

class Handler implements ExceptionHandlerContract
{
    use ReflectsClosures;

    /**
     * Context key for the per-request reported exception deduplication map.
     */
    public const string REPORTED_EXCEPTION_MAP_CONTEXT_KEY = '__foundation.errors.reported_exception_map';

    /**
     * Context key for after-response callbacks.
     */
    public const string AFTER_RESPONSE_CONTEXT_KEY = '__foundation.errors.after_response';

    /**
     * Context key for the exception currently being reported.
     */
    public const string CURRENTLY_REPORTING_CONTEXT_KEY = '__foundation.errors.currently_reporting';

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string>
     */
    protected array $dontReport = [];

    /**
     * The callbacks that should be used during reporting.
     *
     * @var ReportableHandler[]
     */
    protected array $reportCallbacks = [];

    /**
     * The callbacks that should be used to build exception context data.
     *
     * @var array<int, Closure(Throwable, array<array-key, mixed>): array<array-key, mixed>>
     */
    protected array $contextCallbacks = [];

    /**
     * The callbacks that should be used to determine if an exception should not be reported.
     *
     * @var Closure[]
     */
    protected array $dontReportCallbacks = [];

    /**
     * A list of the exception types that should stop job retries.
     *
     * @var array<int, class-string>
     */
    protected array $dontRetry = [];

    /**
     * The callbacks that inspect exceptions to determine if they should stop job retries.
     *
     * @var array<int, Closure>
     */
    protected array $dontRetryCallbacks = [];

    /**
     * The callbacks that should be used to throttle reportable exceptions.
     *
     * @var Closure[]
     */
    protected array $throttleCallbacks = [];

    /**
     * The callbacks that should be used during rendering.
     *
     * @var Closure[]
     */
    protected array $renderCallbacks = [];

    /**
     * The callback that determines if the exception handler response should be JSON.
     *
     * @var null|callable
     */
    protected $shouldRenderJsonWhenCallback;

    /**
     * The callback that prepares responses to be returned to the browser.
     *
     * @var null|callable
     */
    protected $finalizeResponseCallback;

    /**
     * The callbacks invoked before final response customization.
     *
     * @var array<int, Closure(SymfonyResponse, Throwable, Request): mixed>
     */
    protected array $beforeRespondingCallbacks = [];

    /**
     * The registered exception mappings.
     *
     * @var array<string, Closure>
     */
    protected array $exceptionMap = [];

    /**
     * A map of exceptions with their corresponding custom log levels.
     *
     * @var array<class-string, LogLevel::*>
     */
    protected array $levels = [];

    /**
     * A list of the internal exception types that should not be reported.
     *
     * @var array<int, class-string>
     */
    protected array $internalDontReport = [
        AuthenticationException::class,
        AuthorizationException::class,
        BackedEnumCaseNotFoundException::class,
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        OriginMismatchException::class,
        RecordNotFoundException::class,
        RecordsNotFoundException::class,
        RequestExceptionInterface::class,
        TokenMismatchException::class,
        ValidationException::class,
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected array $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Indicate that an exception instance should only be reported once.
     */
    protected bool $withoutDuplicates = false;

    /**
     * Create a new exception handler instance.
     */
    public function __construct(
        protected Container $container
    ) {
        $this->register();
    }

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
    }

    /**
     * Register a reportable callback.
     *
     * The callback receives exceptions matching its first parameter type, along with
     * the exception's log context. Returning false stops further reporting.
     *
     * The callback persists on the shared handler and affects exception reporting
     * for every subsequent request and job in the worker.
     */
    #[BootOnly(whenShared: true)]
    public function reportable(callable $reportUsing): ReportableHandler
    {
        if (! $reportUsing instanceof Closure) {
            $reportUsing = Closure::fromCallable($reportUsing);
        }

        return tap(new ReportableHandler($reportUsing), function ($callback) {
            $this->reportCallbacks[] = $callback;
        });
    }

    /**
     * Register a renderable callback.
     *
     * The callback persists on the shared handler and affects exception rendering
     * for every subsequent request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function renderable(callable $renderUsing): static
    {
        if (! $renderUsing instanceof Closure) {
            $renderUsing = Closure::fromCallable($renderUsing);
        }

        $this->renderCallbacks[] = $renderUsing;

        return $this;
    }

    /**
     * Register a new exception mapping.
     *
     * The mapping persists on the shared handler and affects exception reporting
     * and rendering for every subsequent request and job in the worker.
     *
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function map(callable|string $from, Closure|string|null $to = null): static
    {
        if (is_string($to)) {
            $to = fn ($exception) => new $to('', 0, $exception);
        }

        if (is_callable($from) && is_null($to)) {
            $from = $this->firstClosureParameterType($to = $from);
        }

        if (! is_string($from) || ! $to instanceof Closure) {
            throw new InvalidArgumentException('Invalid exception mapping.');
        }

        $this->exceptionMap[$from] = $to;

        return $this;
    }

    /**
     * Indicate that the given exception type should not be reported.
     *
     * Alias of "ignore".
     *
     * The exception types persist on the shared handler and affect exception
     * reporting for every subsequent request and job in the worker.
     *
     * @param array<int, class-string>|class-string $exceptions
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontReport(array|string $exceptions): static
    {
        return $this->ignore($exceptions);
    }

    /**
     * Register a callback to determine if an exception should not be reported.
     *
     * The callback persists on the shared handler and affects exception reporting
     * for every subsequent request and job in the worker.
     *
     * @param (callable(Throwable): bool) $dontReportWhen
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontReportWhen(callable $dontReportWhen): static
    {
        if (! $dontReportWhen instanceof Closure) {
            $dontReportWhen = Closure::fromCallable($dontReportWhen);
        }

        $this->dontReportCallbacks[] = $dontReportWhen;

        return $this;
    }

    /**
     * Indicate that the given exception type should not be reported.
     *
     * The exception types persist on the shared handler and affect exception
     * reporting for every subsequent request and job in the worker.
     *
     * @param array<int, class-string>|class-string $exceptions
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function ignore(array|string $exceptions): static
    {
        $exceptions = Arr::wrap($exceptions);

        $this->dontReport = array_values(array_unique(array_merge($this->dontReport, $exceptions)));

        return $this;
    }

    /**
     * Indicate that jobs should stop retrying for the given exception types.
     *
     * The exception types persist on the shared handler and affect every
     * subsequently failed job in the worker.
     *
     * @param array<int, class-string>|class-string $exceptions
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontRetry(array|string $exceptions): static
    {
        $exceptions = Arr::wrap($exceptions);

        $this->dontRetry = array_values(array_unique(array_merge($this->dontRetry, $exceptions)));

        return $this;
    }

    /**
     * Register a callback to determine if jobs should stop retrying for an exception.
     *
     * The callback persists on the shared handler and affects job retry decisions
     * for every subsequent job in the worker.
     *
     * @template TException of Throwable
     *
     * @param callable(TException): bool $dontRetryWhen
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontRetryWhen(callable $dontRetryWhen): static
    {
        if (! $dontRetryWhen instanceof Closure) {
            $dontRetryWhen = Closure::fromCallable($dontRetryWhen);
        }

        $this->dontRetryCallbacks[] = $dontRetryWhen;

        return $this;
    }

    /**
     * Determine if jobs should stop retrying for the given exception.
     */
    public function shouldStopRetries(Throwable $e): bool
    {
        if (Arr::first(
            $this->dontRetry,
            static fn (string $type): bool => $e instanceof $type,
        ) !== null) {
            return true;
        }

        foreach ($this->dontRetryCallbacks as $dontRetryCallback) {
            $parameters = (new ReflectionFunction($dontRetryCallback))->getParameters();

            if ($parameters !== []) {
                $parameter = $parameters[0];
                $reflectionType = $parameter->getType();
                $classNames = Reflector::getParameterClassNames($parameter);

                // Intersections retain AND semantics; flattening them would turn DNF types into ordinary unions.
                $intersections = match (true) {
                    $reflectionType instanceof ReflectionIntersectionType => [$reflectionType],
                    $reflectionType instanceof ReflectionUnionType => array_values(array_filter(
                        $reflectionType->getTypes(),
                        static fn (ReflectionType $member): bool => $member instanceof ReflectionIntersectionType,
                    )),
                    default => [],
                };

                $matchesClass = array_any(
                    $classNames,
                    static fn (string $className): bool => is_a($e, $className),
                );
                $matchesIntersection = array_any(
                    $intersections,
                    static fn (ReflectionIntersectionType $intersection): bool => array_all(
                        $intersection->getTypes(),
                        static fn (ReflectionType $member): bool => is_a($e, (string) $member),
                    ),
                );

                if (($classNames !== [] || $intersections !== [])
                    && ! $matchesClass
                    && ! $matchesIntersection) {
                    continue;
                }
            }

            if ($dontRetryCallback($e) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Indicate that the given attributes should never be flashed to the session on validation errors.
     *
     * The attributes persist on the shared handler and are omitted from every
     * subsequent validation redirect in the worker. A name without a dot is
     * omitted at any depth of the input; a name with a dot is one exact path.
     *
     * @param array<int, string>|string $attributes
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontFlash(array|string $attributes): static
    {
        $this->dontFlash = array_values(array_unique(
            array_merge($this->dontFlash, Arr::wrap($attributes))
        ));

        return $this;
    }

    /**
     * Set the log level for the given exception type.
     *
     * The level persists on the shared handler and affects how later exceptions
     * of that type are logged in the worker.
     *
     * @param class-string $type
     * @param LogLevel::* $level
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function level(string $type, string $level): static
    {
        $this->levels[$type] = $level;

        return $this;
    }

    /**
     * Report or log an exception.
     *
     * @throws Throwable
     */
    public function report(Throwable $e, array $context = [], ?string $level = null): void
    {
        // Cancellation must not reach user-defined exception mappers.
        // @phpstan-ignore hypervel.cancellation.exactType (a direct cancellation is never reported; a failure carrying it is reported once below)
        if ($e instanceof CanceledException) {
            return;
        }

        // Cancellation unwinds through multiple reporting boundaries. Suppress duplicates
        // using the original exception because mappers may create new wrappers each time.
        $original = $e;
        $canceled = Coroutine::causedByCancellation($e);

        if (($this->withoutDuplicates || $canceled) && $this->reportedExceptionMap()->offsetExists($original)) {
            return;
        }

        $e = $this->mapException($e);

        if ($this->shouldntReport($e)) {
            // Rejected cleanup failures must not redraw sampling or consume limits at each boundary.
            if ($canceled) {
                $this->reportedExceptionMap()[$original] = false;
            }

            return;
        }

        // reportThrowable() records the mapped exception; retain a distinct original for later boundaries.
        if ($e !== $original) {
            $this->reportedException($original);
        }

        $this->reportThrowable($e, $context, $level);
    }

    /**
     * Report error based on report method on exception or to logger.
     *
     * @param array<array-key, mixed> $context
     * @param null|LogLevel::* $level
     *
     * @throws Throwable
     */
    protected function reportThrowable(Throwable $e, array $context = [], ?string $level = null): void
    {
        $this->reportedException($e);

        if (Reflector::isCallable($reportCallable = [$e, 'report'])
            && $this->container->call($reportCallable) !== false
        ) {
            return;
        }

        $context = $this->whileReporting($e, fn (): array => $this->buildExceptionContext($e, $context));

        // Reportable callbacks run outside the reporting marker, so exceptions they log themselves
        // still receive JsonFormatter enrichment and are not suppressed by OpenTelemetry's handler.
        foreach ($this->reportCallbacks as $reportCallback) {
            if ($reportCallback->handles($e) && $reportCallback($e, $context) === false) {
                return;
            }
        }

        try {
            $logger = $this->newLogger();
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            throw $e;
        }

        $level ??= $this->mapLogLevel($e);

        $this->whileReporting($e, function () use ($logger, $level, $e, $context): void {
            method_exists($logger, $level)
                ? $logger->{$level}($e->getMessage(), $context)
                : $logger->log($level, $e->getMessage(), $context);
        });
    }

    /**
     * Run the callback while the given exception is marked as being reported by this coroutine.
     *
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    protected function whileReporting(Throwable $e, Closure $callback): mixed
    {
        $hadPrevious = CoroutineContext::has(self::CURRENTLY_REPORTING_CONTEXT_KEY);
        $previous = CoroutineContext::get(self::CURRENTLY_REPORTING_CONTEXT_KEY);

        CoroutineContext::set(self::CURRENTLY_REPORTING_CONTEXT_KEY, [
            'coroutineId' => Coroutine::id(),
            'exception' => $e,
        ]);

        try {
            return $callback();
        } finally {
            $hadPrevious
                ? CoroutineContext::set(self::CURRENTLY_REPORTING_CONTEXT_KEY, $previous)
                : CoroutineContext::forget(self::CURRENTLY_REPORTING_CONTEXT_KEY);
        }
    }

    /**
     * Determine if the given exception is being reported by this coroutine.
     */
    public function isReporting(Throwable $e): bool
    {
        $reporting = CoroutineContext::get(self::CURRENTLY_REPORTING_CONTEXT_KEY);

        return is_array($reporting)
            && ($reporting['coroutineId'] ?? null) === Coroutine::id()
            && ($reporting['exception'] ?? null) === $e;
    }

    /**
     * Mark the given exception as reported.
     */
    protected function reportedException(Throwable $e): void
    {
        $this->reportedExceptionMap()[$e] = true;
    }

    /**
     * Determine if the given exception has already been reported.
     */
    protected function hasReportedException(Throwable $e): bool
    {
        return ($this->reportedExceptionMap()[$e] ?? false) === true;
    }

    /**
     * Get the reporting decisions for the current request.
     *
     * True records an accepted exception; false records a rejected cancellation chain.
     *
     * @return WeakMap<Throwable, bool>
     */
    protected function reportedExceptionMap(): WeakMap
    {
        $map = CoroutineContext::get(self::REPORTED_EXCEPTION_MAP_CONTEXT_KEY);

        if (! $map instanceof WeakMap) {
            $map = new WeakMap;
            CoroutineContext::set(self::REPORTED_EXCEPTION_MAP_CONTEXT_KEY, $map);
        }

        return $map;
    }

    /**
     * Determine if the exception should be reported.
     */
    public function shouldReport(Throwable $e): bool
    {
        // Later checks must not sample or consume a rate limit again after a reporting decision.
        return $this->reportedExceptionMap()[$e] ?? ! $this->shouldntReport($e);
    }

    /**
     * Determine if the exception is in the "do not report" list.
     */
    protected function shouldntReport(Throwable $e): bool
    {
        // @phpstan-ignore hypervel.cancellation.exactType (a direct cancellation is never reported; a failure carrying it is reported once)
        if ($e instanceof CanceledException) {
            return true;
        }

        if ($this->withoutDuplicates && $this->hasReportedException($e)) {
            return true;
        }

        if ($e instanceof ShouldntReport) {
            return true;
        }

        $dontReport = array_merge($this->dontReport, $this->internalDontReport);

        if (! is_null(Arr::first($dontReport, fn ($type) => $e instanceof $type))) {
            return true;
        }

        foreach ($this->dontReportCallbacks as $dontReportCallback) {
            if ($dontReportCallback($e) === true) {
                return true;
            }
        }

        return rescue(fn () => with($this->throttle($e), function ($throttle) use ($e) {
            if ($throttle instanceof Unlimited || $throttle === null) {
                return false;
            }

            if ($throttle instanceof Lottery) {
                return ! $throttle($e);
            }

            // The package hashes the complete policy identity, so Laravel's
            // protected hashThrottleKeys opt-out is intentionally omitted.
            $key = $throttle->key ?: 'hypervel:foundation:exceptions:' . $e::class;

            return ! $this->container->make(RateLimiter::class)->attempt(
                $throttle->by($key),
                fn (): bool => true,
            );
        }), rescue: false, report: false);
    }

    /**
     * Throttle the given exception.
     */
    protected function throttle(Throwable $e): Lottery|AdmissionPolicy|null
    {
        foreach ($this->throttleCallbacks as $throttleCallback) {
            foreach ($this->firstClosureParameterTypes($throttleCallback) as $type) {
                if (is_a($e, $type)) {
                    $response = $throttleCallback($e);

                    if (! is_null($response)) {
                        return $response;
                    }
                }
            }
        }

        return Limit::none();
    }

    /**
     * Specify the callback that should be used to throttle reportable exceptions.
     *
     * The callback persists on the shared handler and affects exception reporting
     * for every subsequent request and job in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function throttleUsing(callable $throttleUsing): static
    {
        if (! $throttleUsing instanceof Closure) {
            $throttleUsing = Closure::fromCallable($throttleUsing);
        }

        $this->throttleCallbacks[] = $throttleUsing;

        return $this;
    }

    /**
     * Remove the given exception class from the list of exceptions that should be ignored.
     *
     * The exception lists persist on the shared handler and affect exception
     * reporting for every subsequent request and job in the worker.
     *
     * @param array<int, class-string>|class-string $exceptions
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function stopIgnoring(array|string $exceptions): static
    {
        $exceptions = Arr::wrap($exceptions);

        $this->dontReport = (new Collection($this->dontReport))
            ->diff($exceptions)
            ->values()
            ->all();

        $this->internalDontReport = (new Collection($this->internalDontReport))
            ->diff($exceptions)
            ->values()
            ->all();

        return $this;
    }

    /**
     * Create the context array for logging the given exception.
     */
    public function contextForException(Throwable $e): array
    {
        return $this->buildExceptionContext($e);
    }

    /**
     * Create the context array for logging the given exception.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    protected function buildExceptionContext(Throwable $e, array $context = []): array
    {
        return array_replace(
            $this->buildContextForException($e),
            $this->context(),
            $context,
            ['exception' => $e]
        );
    }

    /**
     * Create the context for the given exception.
     */
    public function buildContextForException(Throwable $e): array
    {
        return $this->exceptionContext($e);
    }

    /**
     * Get the default exception context variables for logging.
     *
     * @return array<array-key, mixed>
     */
    protected function exceptionContext(Throwable $e): array
    {
        $context = [];

        if (method_exists($e, 'context')) {
            $context = $e->context();
        }

        foreach ($this->contextCallbacks as $callback) {
            $context = array_replace($context, $callback($e, $context));
        }

        return $context;
    }

    /**
     * Get the default context variables for logging.
     *
     * @return array<array-key, mixed>
     */
    protected function context(): array
    {
        try {
            return array_filter([
                'userId' => Auth::id(),
            ]);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return [];
        }
    }

    /**
     * Register a closure that should be used to build exception context data.
     *
     * The closure persists on the shared handler and runs for every
     * subsequently logged exception in the worker.
     *
     * @param Closure(Throwable, array<array-key, mixed>): array<array-key, mixed> $contextCallback
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function buildContextUsing(Closure $contextCallback): static
    {
        $this->contextCallbacks[] = $contextCallback;

        return $this;
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @throws Throwable
     */
    public function render(Request $request, Throwable $e): SymfonyResponse
    {
        if (Coroutine::causedByCancellation($e)) {
            throw $e;
        }

        $e = $this->mapException($e);

        if (method_exists($e, 'render') && $response = $e->render($request)) {
            return $this->finalizeRenderedResponse(
                $request,
                Router::toResponse($request, $response),
                $e
            );
        }

        if ($e instanceof Responsable) {
            return $this->finalizeRenderedResponse($request, $e->toResponse($request), $e);
        }

        $e = $this->prepareException($e);

        if ($response = $this->renderViaCallbacks($request, $e)) {
            return $this->finalizeRenderedResponse($request, $response, $e);
        }

        return $this->finalizeRenderedResponse($request, match (true) {
            $e instanceof HttpResponseException => $e->getResponse(),
            $e instanceof AuthenticationException => $this->unauthenticated($request, $e),
            $e instanceof ValidationException => $this->convertValidationExceptionToResponse($e, $request),
            default => $this->renderExceptionResponse($request, $e),
        }, $e);
    }

    /**
     * Prepare the final, rendered response to be returned to the browser.
     */
    protected function finalizeRenderedResponse(Request $request, SymfonyResponse $response, Throwable $e): SymfonyResponse
    {
        $response->headers->set('Server', 'Hypervel');

        if ($callbacks = $this->afterResponseCallbacks()) {
            foreach ($callbacks as $callback) {
                $response = $callback($response, $e, $request) ?: $response;
            }
        }

        foreach ($this->beforeRespondingCallbacks as $callback) {
            $callback($response, $e, $request);
        }

        return $this->finalizeResponseCallback
            ? call_user_func($this->finalizeResponseCallback, $response, $e, $request)
            : $response;
    }

    /**
     * Register a callback before final exception response customization.
     *
     * The callback is shared by every request in the worker. Callback
     * return values are ignored.
     *
     * @param callable(SymfonyResponse, Throwable, Request): mixed $callback
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function beforeResponding(callable $callback): static
    {
        $this->beforeRespondingCallbacks[] = Closure::fromCallable($callback);

        return $this;
    }

    /**
     * Register a callback to be called after an HTTP error response is rendered.
     */
    public function afterResponse(callable $callback): void
    {
        CoroutineContext::override(self::AFTER_RESPONSE_CONTEXT_KEY, function ($callbacks) use ($callback) {
            $callbacks = $callbacks ?: [];
            $callbacks[] = $callback;

            return $callbacks;
        });
    }

    /**
     * Get the callbacks that should be called after an HTTP error response is rendered.
     *
     * @return array<int, callable(SymfonyResponse, Throwable, Request): mixed>
     */
    protected function afterResponseCallbacks(): array
    {
        return CoroutineContext::get(self::AFTER_RESPONSE_CONTEXT_KEY, []);
    }

    /**
     * Prepare the final, rendered response for an exception using the given callback.
     *
     * The callback replaces the shared handler's response callback for every
     * subsequent request in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function respondUsing(callable $callback): static
    {
        $this->finalizeResponseCallback = $callback;

        return $this;
    }

    /**
     * Prepare exception for rendering.
     */
    protected function prepareException(Throwable $e): Throwable
    {
        return match (true) {
            $e instanceof BackedEnumCaseNotFoundException => new NotFoundHttpException($e->getMessage(), $e),
            $e instanceof ModelNotFoundException => new NotFoundHttpException($e->getMessage(), $e),
            $e instanceof AuthorizationException && $e->hasStatus() => new HttpException(
                $e->status(),
                $e->response()?->message() ?: (Response::$statusTexts[$e->status()] ?? 'Whoops, looks like something went wrong.'),
                $e
            ),
            $e instanceof AuthorizationException && ! $e->hasStatus() => new AccessDeniedHttpException($e->getMessage(), $e),
            $e instanceof OriginMismatchException => new HttpException(403, $e->getMessage(), $e),
            $e instanceof TokenMismatchException => new HttpException(419, $e->getMessage(), $e),
            $e instanceof RequestExceptionInterface => new BadRequestHttpException('Bad request.', $e),
            $e instanceof RecordNotFoundException => new NotFoundHttpException('Not found.', $e),
            $e instanceof RecordsNotFoundException => new NotFoundHttpException('Not found.', $e),
            default => $e,
        };
    }

    /**
     * Map the exception using a registered mapper if possible.
     */
    protected function mapException(Throwable $e): Throwable
    {
        if (method_exists($e, 'getInnerException')
            && ($inner = $e->getInnerException()) instanceof Throwable
        ) {
            return $inner;
        }

        foreach ($this->exceptionMap as $class => $mapper) {
            if (is_a($e, $class)) {
                return $mapper($e);
            }
        }

        return $e;
    }

    /**
     * Try to render a response from request and exception via render callbacks.
     */
    protected function renderViaCallbacks(Request $request, Throwable $e): ?SymfonyResponse
    {
        foreach ($this->renderCallbacks as $renderCallback) {
            foreach ($this->firstClosureParameterTypes($renderCallback) as $type) {
                if (is_a($e, $type)) {
                    if ($response = $renderCallback($e, $request)) {
                        return $response;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Render a default exception response if any.
     */
    protected function renderExceptionResponse(Request $request, Throwable $e): Response|JsonResponse|RedirectResponse
    {
        return $this->shouldReturnJson($request, $e)
            ? $this->prepareJsonResponse($request, $e)
            : $this->prepareResponse($request, $e);
    }

    /**
     * Convert an authentication exception into a response.
     */
    protected function unauthenticated(Request $request, AuthenticationException $exception): Response|JsonResponse|RedirectResponse
    {
        if ($this->shouldReturnJson($request, $exception)) {
            return response()->json(['message' => $exception->getMessage()], 401);
        }

        $redirectTo = $exception->redirectTo($request);

        if (! $redirectTo) {
            return response()->noContent(401);
        }

        return redirect()->guest($redirectTo);
    }

    /**
     * Create a response object from the given validation exception.
     */
    protected function convertValidationExceptionToResponse(ValidationException $e, Request $request): SymfonyResponse
    {
        if ($e->response) {
            return $e->response;
        }

        return $this->shouldReturnJson($request, $e)
            ? $this->invalidJson($request, $e)
            : $this->invalid($request, $e);
    }

    /**
     * Convert a validation exception into a response.
     */
    protected function invalid(Request $request, ValidationException $exception): RedirectResponse
    {
        $redirect = redirect($exception->redirectTo ?? url()->previous());

        if (CoroutineContext::get(Store::CONTEXT_KEY)) {
            $errorBag = $request->input('_error_bag');

            $redirect->withInput($this->inputToFlash($request->input()))
                ->withErrors($exception->errors(), is_string($errorBag) ? $errorBag : $exception->errorBag);
        }

        return $redirect;
    }

    /**
     * Get the input to flash to the session for a validation redirect.
     *
     * Unlike upstream, a "dontFlash" name without a dot is removed at any depth,
     * so a nested field such as "account[password]" is not flashed either.
     *
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    protected function inputToFlash(array $input): array
    {
        $names = [];
        $paths = [];

        foreach ($this->dontFlash as $attribute) {
            if (str_contains($attribute, '.')) {
                $paths[] = $attribute;
            } else {
                $names[$attribute] = true;
            }
        }

        return $this->withoutInputNamed(Arr::except($input, $paths), $names);
    }

    /**
     * Remove the named inputs from the array at any depth.
     *
     * @param array<array-key, mixed> $input
     * @param array<string, true> $names
     * @return array<array-key, mixed>
     */
    private function withoutInputNamed(array $input, array $names): array
    {
        foreach ($input as $key => $value) {
            // List positions are integers and never name a field.
            if (is_string($key) && isset($names[$key])) {
                unset($input[$key]);
            } elseif (is_array($value)) {
                $input[$key] = $this->withoutInputNamed($value, $names);
            }
        }

        return $input;
    }

    /**
     * Convert a validation exception into a JSON response.
     */
    protected function invalidJson(Request $request, ValidationException $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'errors' => $exception->errors(),
        ], $exception->status);
    }

    /**
     * Determine if the exception handler response should be JSON.
     */
    protected function shouldReturnJson(Request $request, Throwable $e): bool
    {
        return $this->shouldRenderJsonWhenCallback
            ? call_user_func($this->shouldRenderJsonWhenCallback, $request, $e)
            : $request->expectsJson();
    }

    /**
     * Register the callable that determines if the exception handler response should be JSON.
     *
     * The callable replaces the shared handler's JSON check for every subsequent
     * request in the worker.
     *
     * @param callable(Request $request, Throwable): bool $callback
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function shouldRenderJsonWhen(callable $callback): static
    {
        $this->shouldRenderJsonWhenCallback = $callback;

        return $this;
    }

    /**
     * Prepare a response for the given exception.
     */
    protected function prepareResponse(Request $request, Throwable $e): Response|RedirectResponse
    {
        if (! $this->isHttpException($e) && config()->boolean('app.debug')) {
            return $this->toHypervelResponse($this->convertExceptionToResponse($e), $e)->prepare($request);
        }

        if (! $this->isHttpException($e)) {
            $e = new HttpException(500, $e->getMessage(), $e);
        }

        return $this->toHypervelResponse(
            $this->renderHttpException($e),
            $e
        )->prepare($request);
    }

    /**
     * Create a Symfony response for the given exception.
     */
    protected function convertExceptionToResponse(Throwable $e): SymfonyResponse
    {
        return new SymfonyResponse(
            $this->renderExceptionContent($e),
            $this->isHttpException($e) ? $e->getStatusCode() : 500,
            $this->isHttpException($e) ? $e->getHeaders() : []
        );
    }

    /**
     * Get the response content for the given exception.
     */
    protected function renderExceptionContent(Throwable $e): string
    {
        try {
            if (config()->boolean('app.debug')) {
                if ($this->container->bound(ExceptionRenderer::class)) {
                    return $this->renderExceptionWithCustomRenderer($e);
                }
                if ($this->container->bound(Renderer::class)) {
                    return $this->container->make(Renderer::class)->render(request(), $e);
                }
            }

            return $this->renderExceptionWithSymfony($e, config()->boolean('app.debug'));
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return $this->renderExceptionWithSymfony($e, config()->boolean('app.debug'));
        }
    }

    /**
     * Render an exception to a string using the registered ExceptionRenderer.
     */
    protected function renderExceptionWithCustomRenderer(Throwable $e): string
    {
        return app(ExceptionRenderer::class)->render($e);
    }

    /**
     * Render an exception to a string using Symfony.
     */
    protected function renderExceptionWithSymfony(Throwable $e, bool $debug): string
    {
        $renderer = new SymfonyHtmlErrorRenderer($debug);

        return $renderer->render($e)->getAsString();
    }

    /**
     * Render the given HttpException.
     *
     * @throws Throwable
     */
    protected function renderHttpException(HttpExceptionInterface $e): SymfonyResponse
    {
        $this->registerErrorViewPaths();

        if ($view = $this->getHttpExceptionView($e)) {
            try {
                return response()->view(
                    $view,
                    [
                        'errors' => new ViewErrorBag,
                        'exception' => $e,
                    ],
                    $e->getStatusCode(),
                    $e->getHeaders()
                );
            } catch (Throwable $t) {
                if (Coroutine::causedByCancellation($t)) {
                    throw $t;
                }

                config()->boolean('app.debug') && throw $t;

                $this->report($t);
            }
        }

        return $this->convertExceptionToResponse($e);
    }

    /**
     * Register the error template hint paths.
     */
    protected function registerErrorViewPaths(): void
    {
        (new RegisterErrorViewPaths)();
    }

    /**
     * Get the view used to render HTTP exceptions.
     */
    protected function getHttpExceptionView(HttpExceptionInterface $e): ?string
    {
        $view = 'errors::' . $e->getStatusCode();

        if (view()->exists($view)) {
            return $view;
        }

        $view = substr($view, 0, -2) . 'xx';

        if (view()->exists($view)) {
            return $view;
        }

        return null;
    }

    /**
     * Map the given exception into a Hypervel response.
     */
    protected function toHypervelResponse(SymfonyResponse $response, Throwable $e): Response|RedirectResponse
    {
        if ($response instanceof SymfonyRedirectResponse) {
            $response = new RedirectResponse(
                $response->getTargetUrl(),
                $response->getStatusCode(),
                $response->headers->all()
            );
        } else {
            $response = response(
                $response->getContent(),
                $response->getStatusCode(),
                $response->headers->all()
            );
        }

        return $response->withException($e);
    }

    /**
     * Prepare a JSON response for the given exception.
     */
    protected function prepareJsonResponse(Request $request, Throwable $e): JsonResponse
    {
        return response()->json(
            $this->convertExceptionToArray($e),
            $this->isHttpException($e) ? $e->getStatusCode() : 500,
            $this->isHttpException($e) ? $e->getHeaders() : [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Convert the given exception to an array.
     *
     * @return array<string, mixed>
     */
    protected function convertExceptionToArray(Throwable $e): array
    {
        return config()->boolean('app.debug') ? [
            'message' => $e->getMessage(),
            'exception' => $e::class,
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => (new Collection($e->getTrace()))->map(fn ($trace) => Arr::except($trace, ['args']))->all(),
        ] : [
            'message' => $this->isHttpException($e) ? $e->getMessage() : 'Server Error',
        ];
    }

    /**
     * Render an exception to the console.
     */
    public function renderForConsole(OutputInterface $output, Throwable $e): void
    {
        if (Coroutine::causedByCancellation($e)) {
            throw $e;
        }

        if ($e instanceof CommandNotFoundException) {
            $message = (new Stringable($e->getMessage()))->explode('.')->first();

            if (! empty($alternatives = $e->getAlternatives())) {
                $message .= '. Did you mean one of these?';

                (new Error($output))->render($message);
                (new BulletList($output))->render($alternatives);

                $output->writeln('');
            } else {
                (new Error($output))->render($message);
            }

            return;
        }

        (new ConsoleApplication)->renderThrowable($e, $output);
    }

    /**
     * Do not report duplicate exceptions.
     *
     * The setting persists on the shared handler and applies to every subsequent
     * request and job in the worker.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function dontReportDuplicates(): static
    {
        $this->withoutDuplicates = true;

        return $this;
    }

    /**
     * Determine if the given exception is an HTTP exception.
     *
     * @phpstan-assert-if-true HttpException $e
     */
    protected function isHttpException(Throwable $e): bool
    {
        return $e instanceof HttpExceptionInterface;
    }

    /**
     * Map the exception to a log level.
     *
     * @return LogLevel::*
     */
    protected function mapLogLevel(Throwable $e): string
    {
        return Arr::first(
            $this->levels,
            fn ($level, $type) => $e instanceof $type,
            LogLevel::ERROR
        );
    }

    /**
     * Create a new logger instance.
     */
    protected function newLogger(): LoggerInterface
    {
        return $this->container->make(LoggerInterface::class);
    }
}
