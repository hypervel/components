<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlShareHandleState;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Multiplexing;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\TransferStats;
use GuzzleHttp\TransportSharing;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\Client\Guzzle\HandlerFactory;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Assert as PHPUnit;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;

use function array_key_exists;
use function array_values;
use function count;
use function get_resource_type;
use function is_array;
use function is_callable;
use function is_finite;
use function is_float;
use function is_int;
use function is_nan;
use function is_null;
use function is_resource;
use function is_scalar;
use function is_string;
use function json_encode;
use function spl_object_id;

/**
 * @mixin PendingRequest<false>
 */
class Factory
{
    use Macroable {
        __call as macroCall;
    }

    protected const string GLOBAL_CONFIGURATION_DISABLED_CONTEXT_KEY_PREFIX = '__http.global_configuration_disabled.';

    /**
     * The middleware to apply to every request.
     *
     * @var list<callable>
     */
    protected array $globalMiddleware = [];

    /**
     * The options to apply to every request.
     *
     * @var array<string, mixed>|Closure
     */
    protected array|Closure $globalOptions = [];

    /**
     * The stub callables that will handle requests.
     *
     * @var Collection<int, Closure>
     */
    protected Collection $stubCallbacks;

    /**
     * Indicates if the factory is recording requests and responses.
     */
    protected bool $recording = false;

    /**
     * The recorded response array.
     *
     * @var list<array{Request, null|Response}>
     */
    protected array $recorded = [];

    /**
     * All created response sequences.
     *
     * @var list<ResponseSequence>
     */
    protected array $responseSequences = [];

    /**
     * Indicates that an exception should be thrown if any request is not faked.
     */
    protected bool $preventStrayRequests = false;

    /**
     * The URL patterns that are allowed as stray requests.
     *
     * @var list<string>
     */
    protected array $allowedStrayRequestUrls = [];

    /**
     * The configuration for all registered connections.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $connectionConfigs = [];

    /**
     * The resolved low-level transport handlers for registered connections.
     *
     * @var array<string, callable>
     */
    protected array $connectionHandlers = [];

    /**
     * The transport shared by requests without a named connection.
     */
    protected ?Closure $defaultHandler = null;

    /** @var array<string, HttpTransport> */
    private array $connectionTransports = [];

    /** @var array<string, SwooleHandler> */
    private array $swooleHandlers = [];

    private ?SwooleHandler $defaultSwooleHandler = null;

    /**
     * Create a new factory instance.
     */
    public function __construct(protected ?Dispatcher $dispatcher = null)
    {
        $this->stubCallbacks = new Collection;
    }

    /**
     * Add middleware to apply to every request.
     *
     * The middleware persists on the shared factory for the worker lifetime and
     * affects every subsequently created pending request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function globalMiddleware(callable $middleware): static
    {
        $this->globalMiddleware[] = $middleware;

        return $this;
    }

    /**
     * Add request middleware to apply to every request.
     *
     * The middleware persists on the shared factory for the worker lifetime and
     * affects every subsequently created pending request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function globalRequestMiddleware(callable $middleware): static
    {
        $this->globalMiddleware[] = Middleware::mapRequest($middleware);

        return $this;
    }

    /**
     * Add response middleware to apply to every request.
     *
     * The middleware persists on the shared factory for the worker lifetime and
     * affects every subsequently created pending request.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function globalResponseMiddleware(callable $middleware): static
    {
        $this->globalMiddleware[] = Middleware::mapResponse($middleware);

        return $this;
    }

    /**
     * Set the options to apply to every request.
     *
     * The options persist on the shared factory for the worker lifetime and
     * affect every subsequently created pending request.
     *
     * @param array<string, mixed>|Closure $options
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function globalOptions(#[SensitiveParameter] array|Closure $options): static
    {
        $this->globalOptions = $options;

        return $this;
    }

    /**
     * Execute a callback while requests are created without global middleware or global options.
     *
     * @template TReturn
     * @param Closure(): TReturn $callback
     * @return TReturn
     */
    public function withoutGlobalConfiguration(Closure $callback): mixed
    {
        // Callbacks may yield while this factory is shared by other coroutines.
        $contextKey = self::GLOBAL_CONFIGURATION_DISABLED_CONTEXT_KEY_PREFIX . spl_object_id($this);
        $wasDisabled = CoroutineContext::has($contextKey);
        CoroutineContext::set($contextKey, true);

        try {
            return $callback();
        } finally {
            if (! $wasDisabled) {
                CoroutineContext::forget($contextKey);
            }
        }
    }

    /**
     * Create a new response instance for use during stubbing.
     *
     * @param null|array<array-key, mixed>|resource|StreamInterface|string $body
     * @param array<string, mixed> $headers
     */
    public static function response(
        mixed $body = null,
        int $status = 200,
        array $headers = []
    ): PromiseInterface {
        return Create::promiseFor(
            static::psr7Response($body, $status, $headers)
        );
    }

    /**
     * Create a new PSR-7 response instance for use during stubbing.
     *
     * @param null|array<array-key, mixed>|resource|StreamInterface|string $body
     * @param array<string, mixed> $headers
     *
     * @throws InvalidArgumentException
     */
    public static function psr7Response(
        mixed $body = null,
        int $status = 200,
        array $headers = []
    ): Psr7Response {
        if (is_array($body)) {
            try {
                $body = json_encode($body, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('HTTP fake response body could not be JSON encoded.', previous: $exception);
            }

            $headers['Content-Type'] = 'application/json';
        }

        if (! is_string($body) && ! is_null($body) && (! is_resource($body) || get_resource_type($body) !== 'stream') && ! $body instanceof StreamInterface) {
            throw new InvalidArgumentException('HTTP fake response body must be a string, array, stream resource, Psr\Http\Message\StreamInterface, or null.');
        }

        return new Psr7Response($status, static::normalizeResponseHeaders($headers), $body);
    }

    /**
     * Normalize the given fake response headers.
     *
     * @param array<string, mixed> $headers
     * @return array<string, array<array-key, string>|string>
     *
     * @throws InvalidArgumentException
     */
    protected static function normalizeResponseHeaders(array $headers): array
    {
        $normalized = [];

        // Fresh arrays never write through, or keep, references in the caller's data.
        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                if ($value === []) {
                    $normalized[$name] = '';

                    continue;
                }

                $normalizedValue = [];

                foreach ($value as $key => $item) {
                    $normalizedValue[$key] = match (true) {
                        $item === null => '',
                        is_scalar($item) => static::normalizeScalarString($item),
                        $item instanceof Stringable => $item->toString(),
                        default => throw new InvalidArgumentException('HTTP fake response header values must be scalar, null, Hypervel Stringable, or arrays of scalar, null, or Hypervel Stringable values.'),
                    };
                }

                $normalized[$name] = $normalizedValue;

                continue;
            }

            $normalized[$name] = match (true) {
                $value === null => '',
                is_scalar($value) => static::normalizeScalarString($value),
                $value instanceof Stringable => $value->toString(),
                default => throw new InvalidArgumentException('HTTP fake response header values must be scalar, null, Hypervel Stringable, or arrays of scalar, null, or Hypervel Stringable values.'),
            };
        }

        return $normalized;
    }

    /**
     * Normalize a scalar to a string without triggering PHP 8.5 non-finite float warnings.
     */
    protected static function normalizeScalarString(bool|float|int|string $value): string
    {
        if (is_float($value) && ! is_finite($value)) {
            return match (true) {
                is_nan($value) => 'NAN',
                $value > 0 => 'INF',
                default => '-INF',
            };
        }

        return (string) $value;
    }

    /**
     * Create a new RequestException instance for use during stubbing.
     *
     * @param null|array<array-key, mixed>|resource|StreamInterface|string $body
     * @param array<string, mixed> $headers
     */
    public static function failedRequest(
        mixed $body = null,
        int $status = 200,
        array $headers = []
    ): RequestException {
        return new RequestException(new Response(static::psr7Response($body, $status, $headers)));
    }

    /**
     * Create a new connection exception for use during stubbing.
     */
    public static function failedConnection(?string $message = null): Closure
    {
        return function ($request) use ($message) {
            return Create::rejectionFor(
                new ConnectException(
                    $message ?? "cURL error 6: Could not resolve host: {$request->toPsrRequest()->getUri()->getHost()} (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$request->toPsrRequest()->getUri()}.",
                    $request->toPsrRequest(),
                )
            );
        };
    }

    /**
     * Get an invokable object that returns a sequence of responses in order for use during stubbing.
     *
     * The sequence is retained by the shared factory for the worker lifetime.
     *
     * @param array<int, mixed> $responses
     */
    #[TestsOnly(whenShared: true)]
    public function sequence(array $responses = []): ResponseSequence
    {
        return $this->responseSequences[] = new ResponseSequence($responses);
    }

    /**
     * Register a stub callable that will intercept requests and be able to return stub responses.
     *
     * Stubs persist on the shared factory for the worker lifetime and affect
     * every subsequently created pending request.
     *
     * @param null|array<string, array<array-key, mixed>|Closure|int|PromiseInterface|ResponseSequence|string>|Closure $callback
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function fake(array|Closure|null $callback = null): static
    {
        $this->record();

        $this->recorded = [];

        $callback ??= function () {
            return static::response();
        };

        if (is_array($callback)) {
            foreach ($callback as $url => $callable) {
                $this->stubUrl($url, $callable);
            }

            return $this;
        }
        $this->stubCallbacks = $this->stubCallbacks->merge(new Collection([
            function ($request, #[SensitiveParameter] $options) use ($callback) {
                $response = $callback;

                while ($response instanceof Closure) {
                    $response = $response($request, $options);
                }

                if ($response instanceof PromiseInterface && ($options['on_stats'] ?? null) instanceof Closure) {
                    return $response->then(function ($psrResponse) use ($options, $request) {
                        $options['on_stats'](new TransferStats(
                            $request->toPsrRequest(),
                            $psrResponse,
                        ));

                        return $psrResponse;
                    });
                }

                return $response;
            },
        ]));

        return $this;
    }

    /**
     * Register a response sequence for the given URL pattern.
     *
     * The sequence and stub persist on the shared factory for the worker
     * lifetime.
     */
    #[TestsOnly(whenShared: true)]
    public function fakeSequence(string $url = '*'): ResponseSequence
    {
        return tap($this->sequence(), function ($sequence) use ($url) {
            $this->fake([$url => $sequence]);
        });
    }

    /**
     * Stub the given URL using the given callback.
     *
     * The stub persists on the shared factory for the worker lifetime and
     * affects every subsequently created pending request.
     *
     * @param array<array-key, mixed>|Closure|int|PromiseInterface|ResponseSequence|string $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    #[TestsOnly(whenShared: true)]
    public function stubUrl(string $url, array|Closure|int|PromiseInterface|ResponseSequence|string $callback): static
    {
        return $this->fake(function ($request, #[SensitiveParameter] $options) use ($url, $callback) {
            $pattern = Str::start($url, '*');
            $requestUrl = $request->url();

            if (! Str::is($pattern, $requestUrl) && ! Str::is($pattern, Str::finish($requestUrl, '/'))) {
                return;
            }

            if (is_int($callback)) {
                if ($callback >= 100 && $callback < 600) {
                    return static::response(status: $callback);
                }

                throw new InvalidArgumentException('HTTP status code must be between 100 and 599.');
            }

            if (is_string($callback)) {
                return static::response($callback);
            }

            if ($callback instanceof Closure || $callback instanceof ResponseSequence) {
                return $callback($request, $options);
            }

            return $callback;
        });
    }

    /**
     * Indicate that an exception should be thrown if any request is not faked.
     *
     * The policy persists on the shared factory for the worker lifetime and
     * affects every subsequently created pending request.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function preventStrayRequests(bool $prevent = true): static
    {
        $this->preventStrayRequests = $prevent;

        return $this;
    }

    /**
     * Determine if stray requests are being prevented.
     */
    public function preventingStrayRequests(): bool
    {
        return $this->preventStrayRequests;
    }

    /**
     * Indicate that an exception should not be thrown if any request is not faked.
     *
     * The policy persists on the shared factory for the worker lifetime and
     * affects every subsequently created pending request.
     *
     * @param null|array<int, string> $only
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function allowStrayRequests(?array $only = null): static
    {
        if (is_null($only)) {
            $this->preventStrayRequests(false);
            $this->allowedStrayRequestUrls = [];
        } else {
            $this->allowedStrayRequestUrls = array_values($only);
        }

        return $this;
    }

    /**
     * Begin recording request / response pairs.
     *
     * Recording persists on the shared factory for the worker lifetime and
     * retains every subsequently completed request attempt.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function record(): static
    {
        $this->recording = true;

        return $this;
    }

    /**
     * Record a request response pair.
     */
    public function recordRequestResponsePair(Request $request, ?Response $response): void
    {
        if ($this->recording) {
            $this->recorded[] = [$request, $response];
        }
    }

    /**
     * Assert that a request / response pair was recorded matching a given truth test.
     */
    public function assertSent(callable $callback): void
    {
        PHPUnit::assertTrue(
            $this->recorded($callback)->isNotEmpty(),
            'An expected request was not recorded.'
        );
    }

    /**
     * Assert that the given request was sent in the given order.
     *
     * @param list<callable|string> $callbacks
     */
    public function assertSentInOrder(array $callbacks): void
    {
        $this->assertSentCount(count($callbacks));

        foreach ($callbacks as $index => $url) {
            $callback = is_callable($url) ? $url : function ($request) use ($url) {
                return $request->url() == $url;
            };

            PHPUnit::assertTrue(
                $callback(
                    $this->recorded[$index][0],
                    $this->recorded[$index][1]
                ),
                'An expected request (#' . ($index + 1) . ') was not recorded.'
            );
        }
    }

    /**
     * Assert that a request / response pair was not recorded matching a given truth test.
     */
    public function assertNotSent(callable $callback): void
    {
        PHPUnit::assertTrue(
            $this->recorded($callback)->isEmpty(),
            'Unexpected request was recorded.'
        );
    }

    /**
     * Assert that no request / response pair was recorded.
     */
    public function assertNothingSent(): void
    {
        PHPUnit::assertEmpty(
            $this->recorded,
            'Requests were recorded.'
        );
    }

    /**
     * Assert how many requests have been recorded.
     */
    public function assertSentCount(int $count): void
    {
        PHPUnit::assertCount($count, $this->recorded);
    }

    /**
     * Assert that every created response sequence is empty.
     */
    public function assertSequencesAreEmpty(): void
    {
        foreach ($this->responseSequences as $responseSequence) {
            PHPUnit::assertTrue(
                $responseSequence->isEmpty(),
                'Not all response sequences are empty.'
            );
        }
    }

    /**
     * Get a collection of the request / response pairs matching the given truth test.
     *
     * @param null|(callable(Request, null|Response): bool) $callback
     * @return Collection<int, array{Request, null|Response}>
     */
    public function recorded(?callable $callback = null): Collection
    {
        if (empty($this->recorded)) {
            return new Collection;
        }

        $collect = new Collection($this->recorded);

        if ($callback) {
            return $collect->filter(fn ($pair) => $callback($pair[0], $pair[1]));
        }

        return $collect;
    }

    /**
     * Create a new pending request instance for this factory.
     *
     * @return PendingRequest<false>
     */
    public function createPendingRequest(): PendingRequest
    {
        return tap($this->newPendingRequest(), function (PendingRequest $request) {
            $request
                ->stub($this->stubCallbacks)
                ->preventStrayRequests($this->preventStrayRequests)
                ->allowStrayRequests($this->allowedStrayRequestUrls);
        });
    }

    /**
     * Instantiate a new pending request instance for this factory.
     *
     * @return PendingRequest<false>
     */
    protected function newPendingRequest(): PendingRequest
    {
        $withoutGlobalConfiguration = CoroutineContext::has(self::GLOBAL_CONFIGURATION_DISABLED_CONTEXT_KEY_PREFIX . spl_object_id($this));
        $options = $withoutGlobalConfiguration ? [] : value($this->globalOptions);

        if (! is_array($options)) {
            throw new InvalidArgumentException('The global HTTP client options callback must return an array.');
        }

        /** @var PendingRequest<false> $request */
        $request = new PendingRequest($this, $withoutGlobalConfiguration ? [] : $this->globalMiddleware, $options);

        return $request;
    }

    /**
     * Get the current event dispatcher implementation.
     */
    public function getDispatcher(): ?Dispatcher
    {
        return $this->dispatcher;
    }

    /**
     * Set the event dispatcher implementation.
     *
     * The dispatcher persists on the shared factory for the worker lifetime and
     * receives every subsequent HTTP client event.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setDispatcher(?Dispatcher $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Get the array of global middleware.
     *
     * @return list<callable>
     */
    public function getGlobalMiddleware(): array
    {
        return CoroutineContext::has(self::GLOBAL_CONFIGURATION_DISABLED_CONTEXT_KEY_PREFIX . spl_object_id($this))
            ? []
            : $this->globalMiddleware;
    }

    /**
     * Register a connection with the given name and configuration.
     *
     * The connection preset and shared transport handler registry persist on
     * the shared factory for the worker lifetime.
     *
     * @param array<string, mixed> $config
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function registerConnection(string $name, #[SensitiveParameter] array $config = []): static
    {
        return $this->setConnectionConfig($name, $config);
    }

    /**
     * Determine if the given HTTP client connection is registered.
     */
    public function hasConnection(string $name): bool
    {
        return array_key_exists($name, $this->connectionConfigs);
    }

    /**
     * Get the shared low-level transport handler for default requests.
     */
    public function getDefaultHandler(): callable
    {
        return $this->defaultHandler ??= $this->createConnectionHandler([])(...);
    }

    /**
     * Get the shared low-level transport handler for a connection.
     */
    public function getConnectionHandler(string $name): callable
    {
        return $this->getTransportHandler($this->getConnectionTransport($name), $name);
    }

    /**
     * Get the registered transport without building a handler.
     *
     * @internal
     */
    public function getConnectionTransport(string $name): HttpTransport
    {
        return $this->connectionTransports[$name] ?? throw new InvalidArgumentException("Connection [{$name}] is not registered.");
    }

    /**
     * Resolve the selected transport without changing the connection preset.
     *
     * @internal
     */
    public function getTransportHandler(HttpTransport $transport, ?string $name): callable
    {
        if ($transport === HttpTransport::Curl) {
            return $name === null
                ? $this->getDefaultHandler()
                : $this->connectionHandlers[$name] ??= $this->createConnectionHandler($this->connectionHandlerOptions($name));
        }

        if ($name === null) {
            return $this->defaultSwooleHandler ??= new SwooleHandler;
        }

        if (! isset($this->swooleHandlers[$name])) {
            $options = $this->connectionHandlerOptions($name);
            $this->validateSwooleOptions($options);
            $this->swooleHandlers[$name] = new SwooleHandler($options['max_idle_handles'] ?? SwooleHandler::MAX_IDLE_CONNECTIONS);
        }

        return $this->swooleHandlers[$name];
    }

    /**
     * Create a request-owned transport whose DNS pins cannot reach shared caches.
     *
     * @internal
     */
    public function newIsolatedHandler(?string $connection = null): callable
    {
        $options = $this->connectionHandlerOptions($connection);
        $sharing = CurlShareHandleState::normalizeMode($options['transport_sharing'] ?? null, 'transport_sharing');

        if ($sharing === TransportSharing::PERSISTENT_REQUIRE) {
            throw new InvalidArgumentException("HTTP connection [{$connection}] requires persistent transport sharing, which cannot be used with destination pinning.");
        }

        $options['transport_sharing'] = $sharing === TransportSharing::PERSISTENT_PREFER
            ? TransportSharing::HANDLER_PREFER
            : $sharing;

        return $this->createConnectionHandler($options);
    }

    /**
     * Get the transport options owned by a registered connection.
     *
     * @return array<string, mixed>
     */
    protected function connectionHandlerOptions(?string $name): array
    {
        if ($name === null) {
            return [];
        }

        $this->ensureConnectionIsRegistered($name);

        $config = $this->connectionConfigs[$name];
        $handlerOptions = Arr::only($config, ['transport_sharing', 'max_idle_handles', 'max_idle_multi_handlers']);

        if (($config['multiplex'] ?? null) === Multiplexing::NONE) {
            $handlerOptions['multiplex'] = Multiplexing::NONE;
        }

        return $handlerOptions;
    }

    /**
     * Create a reusable transport handler with incremental streaming support.
     *
     * @param array<string, mixed> $options
     */
    protected function createConnectionHandler(#[SensitiveParameter] array $options): callable
    {
        $handler = HandlerFactory::create($options);
        unset($options['max_idle_handles'], $options['max_idle_multi_handlers']);

        return CurlStreamingHandler::wrap($handler, $options, CurlStreamingHandler::MAX_IDLE_CONNECTIONS);
    }

    /**
     * Create new Guzzle client.
     *
     * @param HandlerStack<*> $handlerStack
     */
    public function createClient(HandlerStack $handlerStack, CookieJar $cookies): ClientInterface
    {
        return new Client([
            'handler' => $handlerStack,
            'cookies' => $cookies,
        ]);
    }

    /**
     * Get the configuration for all connections.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getConnectionConfigs(): array
    {
        return $this->connectionConfigs;
    }

    /**
     * Get the configuration for a specific connection.
     *
     * @return array<string, mixed>
     */
    public function getConnectionConfig(string $name): array
    {
        return $this->connectionConfigs[$name] ?? [];
    }

    /**
     * Get the request-option preset for a registered connection.
     *
     * @return array<string, mixed>
     */
    public function getConnectionOptions(string $name): array
    {
        $this->ensureConnectionIsRegistered($name);

        return Arr::except($this->connectionConfigs[$name], ['transport', 'transport_sharing', 'max_idle_handles', 'max_idle_multi_handlers']);
    }

    /**
     * Set the configuration for a specific connection.
     *
     * Reconfiguration replaces the worker-lifetime preset and
     * invalidates its shared transport handler for subsequent requests.
     *
     * @param array<string, mixed> $config
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function setConnectionConfig(string $name, #[SensitiveParameter] array $config): static
    {
        $this->validateConnectionConfig($config);

        $transport = array_key_exists('transport', $config) ? $config['transport'] : HttpTransport::Curl;
        if (is_string($transport)) {
            $transport = HttpTransport::tryFrom($transport);
        }
        if (! $transport instanceof HttpTransport) {
            throw new InvalidArgumentException('The [transport] option must be an HttpTransport case or its backing value.');
        }
        if ($transport === HttpTransport::Swoole) {
            $this->validateSwooleOptions($config);
        }

        $this->connectionConfigs[$name] = $config;
        $this->connectionTransports[$name] = $transport;
        $handler = $this->swooleHandlers[$name] ?? null;
        unset($this->connectionHandlers[$name], $this->swooleHandlers[$name]);
        $handler?->close();

        return $this;
    }

    /**
     * Forget the resolved default and connection handlers.
     *
     * Request-time use forces subsequent requests to rebuild warmed
     * keep-alive, DNS, and TLS session state.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetConnectionHandlers(): static
    {
        $this->connectionHandlers = [];
        $this->defaultHandler = null;
        $this->forgetSwooleHandlers();

        return $this;
    }

    /**
     * Close worker-owned sockets without interrupting requests already in flight.
     *
     * @internal
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetSwooleHandlers(): void
    {
        $default = $this->defaultSwooleHandler;
        $handlers = $this->swooleHandlers;
        $this->defaultSwooleHandler = null;
        $this->swooleHandlers = [];

        $default?->close();
        foreach ($handlers as $handler) {
            $handler->close();
        }
    }

    /**
     * Ensure the given HTTP client connection is registered.
     */
    protected function ensureConnectionIsRegistered(string $name): void
    {
        if (! $this->hasConnection($name)) {
            throw new InvalidArgumentException("Connection [{$name}] is not registered.");
        }
    }

    /**
     * Validate a registered connection configuration.
     *
     * @param array<string, mixed> $config
     */
    protected function validateConnectionConfig(#[SensitiveParameter] array $config): void
    {
        ReservedOptions::reject($config, true, 'registered connection configuration');

        foreach (['max_idle_handles', 'max_idle_multi_handlers'] as $option) {
            if (array_key_exists($option, $config) && (! is_int($config[$option]) || $config[$option] < 0)) {
                throw new InvalidArgumentException("The [{$option}] connection option must be an integer of 0 or more.");
            }
        }
    }

    /**
     * Reject cURL-only settings on a native connection or override.
     *
     * @param array<string, mixed> $options
     */
    private function validateSwooleOptions(#[SensitiveParameter] array $options): void
    {
        if (array_key_exists('max_idle_multi_handlers', $options)) {
            throw new UnsupportedTransportException('max_idle_multi_handlers');
        }
        if (CurlShareHandleState::normalizeMode($options['transport_sharing'] ?? null, 'transport_sharing') !== TransportSharing::NONE) {
            throw new UnsupportedTransportException('transport_sharing');
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Execute a method against a new pending request instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return $this->createPendingRequest()->{$method}(...$parameters);
    }
}
