<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Http\Client\Factory;
use Hypervel\Http\Client\Response;
use Hypervel\Http\Client\ResponseSequence;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;

/**
 * @method static \Hypervel\Http\Client\Factory allowStrayRequests(array|null $only = null)
 * @method static void assertNothingSent()
 * @method static void assertNotSent(callable $callback)
 * @method static void assertSent(callable $callback)
 * @method static void assertSentCount(int $count)
 * @method static void assertSentInOrder(array $callbacks)
 * @method static void assertSequencesAreEmpty()
 * @method static \GuzzleHttp\ClientInterface createClient(\GuzzleHttp\HandlerStack $handlerStack, \GuzzleHttp\Cookie\CookieJar $cookies)
 * @method static \Hypervel\Http\Client\PendingRequest<false> createPendingRequest()
 * @method static \Closure failedConnection(string|null $message = null)
 * @method static \Hypervel\Http\Client\RequestException failedRequest(null|array|resource|\Psr\Http\Message\StreamInterface|string $body = null, int $status = 200, array $headers = [])
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static \Hypervel\Http\Client\Factory forgetConnectionHandlers()
 * @method static array getConnectionConfig(string $name)
 * @method static array getConnectionConfigs()
 * @method static callable getConnectionHandler(string $name)
 * @method static array getConnectionOptions(string $name)
 * @method static callable getDefaultHandler()
 * @method static \Hypervel\Contracts\Events\Dispatcher|null getDispatcher()
 * @method static array getGlobalMiddleware()
 * @method static \Hypervel\Http\Client\Factory globalMiddleware(callable $middleware)
 * @method static \Hypervel\Http\Client\Factory globalOptions(\Closure|array $options)
 * @method static \Hypervel\Http\Client\Factory globalRequestMiddleware(callable $middleware)
 * @method static \Hypervel\Http\Client\Factory globalResponseMiddleware(callable $middleware)
 * @method static bool hasConnection(string $name)
 * @method static bool hasMacro(string $name)
 * @method static void macro(string $name, callable|object $macro)
 * @method static mixed macroCall(string $method, array<array-key, mixed> $parameters)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool preventingStrayRequests()
 * @method static \GuzzleHttp\Psr7\Response psr7Response(null|array|resource|\Psr\Http\Message\StreamInterface|string $body = null, int $status = 200, array $headers = [])
 * @method static \Hypervel\Http\Client\Factory record()
 * @method static \Hypervel\Support\Collection recorded(null|(callable(\Hypervel\Http\Client\Request, null|\Hypervel\Http\Client\Response): bool) $callback = null)
 * @method static void recordRequestResponsePair(\Hypervel\Http\Client\Request $request, \Hypervel\Http\Client\Response|null $response)
 * @method static \Hypervel\Http\Client\Factory registerConnection(string $name, array $config = [])
 * @method static \GuzzleHttp\Promise\PromiseInterface response(null|array|resource|\Psr\Http\Message\StreamInterface|string $body = null, int $status = 200, array $headers = [])
 * @method static \Hypervel\Http\Client\ResponseSequence sequence(array $responses = [])
 * @method static \Hypervel\Http\Client\Factory setConnectionConfig(string $name, array $config)
 * @method static void setDispatcher(\Hypervel\Contracts\Events\Dispatcher|null $dispatcher)
 * @method static TReturn withoutGlobalConfiguration<TReturn>((\Closure(): TReturn) $callback)
 * @method static \Hypervel\Http\Client\PendingRequest accept(string $contentType)
 * @method static \Hypervel\Http\Client\PendingRequest acceptJson()
 * @method static \Hypervel\Http\Client\PendingRequest afterResponse((callable(\Hypervel\Http\Client\Response, null|\Hypervel\Http\Client\Request): mixed) $callback)
 * @method static \Hypervel\Http\Client\PendingRequest asForm()
 * @method static \Hypervel\Http\Client\PendingRequest asJson()
 * @method static \Hypervel\Http\Client\PendingRequest asMultipart()
 * @method static \Hypervel\Http\Client\PendingRequest<T> async<T of bool = true>(T $async = true)
 * @method static \Hypervel\Http\Client\PendingRequest attach(array|string $name, resource|string $contents = '', string|null $filename = null, array $headers = [])
 * @method static array attributes()
 * @method static \Hypervel\Http\Client\PendingRequest baseUrl(string $url)
 * @method static \Hypervel\Http\Client\PendingRequest beforeSending(callable $callback)
 * @method static \Hypervel\Http\Client\PendingRequest bodyFormat(string $format)
 * @method static \Closure buildBeforeSendingHandler()
 * @method static \GuzzleHttp\ClientInterface buildClient()
 * @method static \GuzzleHttp\HandlerStack buildHandlerStack()
 * @method static \Closure buildRecorderHandler()
 * @method static \Closure buildStubHandler()
 * @method static \Hypervel\Http\Client\PendingRequest connection(string $connection, array|null $config = null)
 * @method static \Hypervel\Http\Client\PendingRequest connectTimeout(int|float $seconds)
 * @method static \Hypervel\Http\Client\PendingRequest contentType(string $contentType)
 * @method static \Hypervel\Http\Client\PendingRequest dd()
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface delete(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array $data = [])
 * @method static \Hypervel\Http\Client\PendingRequest dontTruncateExceptions()
 * @method static \Hypervel\Http\Client\PendingRequest dump()
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface get(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array|string|null $query = null)
 * @method static string|null getConnection()
 * @method static array getOptions()
 * @method static \GuzzleHttp\Promise\PromiseInterface|null getPromise()
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface head(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array|string|null $query = null)
 * @method static bool isAllowedRequestUrl(string $url)
 * @method static \Hypervel\Http\Client\PendingRequest maxRedirects(int $max)
 * @method static array mergeOptions(array ...$options)
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface patch(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array $data = [])
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface post(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array $data = [])
 * @method static \Hypervel\Http\Client\PendingRequest prependMiddleware(callable $middleware)
 * @method static \GuzzleHttp\HandlerStack pushHandlers(\GuzzleHttp\HandlerStack $handlerStack)
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface put(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array $data = [])
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface query(string $url, \Hypervel\Contracts\Support\Arrayable|\JsonSerializable|array $data = [])
 * @method static \Hypervel\Http\Client\PendingRequest replaceHeaders(array $headers)
 * @method static \Hypervel\Http\Client\PendingRequest retry(array|int $times, (\Closure(int, \Throwable): int)|int $sleepMilliseconds = 0, null|(callable(null|\Throwable, \Hypervel\Http\Client\PendingRequest, null|string): bool) $when = null, bool $throw = true)
 * @method static \Psr\Http\Message\RequestInterface runBeforeSendingCallbacks(\Psr\Http\Message\RequestInterface $request, array $options)
 * @method static \Hypervel\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface send(string $method, string $url, array $options = [])
 * @method static \Hypervel\Http\Client\PendingRequest setClient(\GuzzleHttp\ClientInterface $client)
 * @method static \Hypervel\Http\Client\PendingRequest setHandler(callable $handler)
 * @method static \Hypervel\Http\Client\PendingRequest sink(resource|\Psr\Http\Message\StreamInterface|string $to)
 * @method static \Hypervel\Http\Client\PendingRequest stub(\Hypervel\Support\Collection|callable $callback)
 * @method static \Hypervel\Http\Client\PendingRequest throw(null|(callable(\Hypervel\Http\Client\Response, \Hypervel\Http\Client\RequestException): mixed) $callback = null)
 * @method static \Hypervel\Http\Client\PendingRequest throwIf(callable|bool $condition, null|(callable(\Hypervel\Http\Client\Response, \Hypervel\Http\Client\RequestException): mixed) $callback = null)
 * @method static \Hypervel\Http\Client\PendingRequest throwUnless(callable|bool $condition, null|(callable(\Hypervel\Http\Client\Response, \Hypervel\Http\Client\RequestException): mixed) $callback = null)
 * @method static \Hypervel\Http\Client\PendingRequest timeout(int|float $seconds)
 * @method static \Hypervel\Http\Client\PendingRequest truncateExceptionsAt(int $length)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Http\Client\PendingRequest|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Http\Client\PendingRequest, bool>|TUnlessReturnType : \Hypervel\Http\Client\PendingRequest|TUnlessReturnType) : \Hypervel\Http\Client\PendingRequest|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Http\Client\PendingRequest): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Http\Client\PendingRequest, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Http\Client\PendingRequest, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Http\Client\PendingRequest|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Http\Client\PendingRequest, bool>|TWhenReturnType : \Hypervel\Http\Client\PendingRequest|TWhenReturnType) : \Hypervel\Http\Client\PendingRequest|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Http\Client\PendingRequest): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Http\Client\PendingRequest, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Http\Client\PendingRequest, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 * @method static \Hypervel\Http\Client\PendingRequest withAttributes(array $attributes)
 * @method static \Hypervel\Http\Client\PendingRequest withBasicAuth(string $username, string $password)
 * @method static \Hypervel\Http\Client\PendingRequest withBody(null|resource|\Psr\Http\Message\StreamInterface|string|\Hypervel\Support\Stringable $content, string|null $contentType = 'application/json')
 * @method static \Hypervel\Http\Client\PendingRequest withCookie(\GuzzleHttp\Cookie\SetCookie $cookie)
 * @method static \Hypervel\Http\Client\PendingRequest withCookies(array $cookies, string $domain)
 * @method static \Hypervel\Http\Client\PendingRequest withDestinationPolicy(\Hypervel\Http\Client\Destinations\DestinationPolicy $policy)
 * @method static \Hypervel\Http\Client\PendingRequest withDigestAuth(string $username, string $password)
 * @method static \Hypervel\Http\Client\PendingRequest withHeader(string $name, mixed $value)
 * @method static \Hypervel\Http\Client\PendingRequest withHeaders(array $headers)
 * @method static \Hypervel\Http\Client\PendingRequest withMiddleware(callable $middleware)
 * @method static \Hypervel\Http\Client\PendingRequest withOptions(array $options)
 * @method static \Hypervel\Http\Client\PendingRequest withoutRedirecting()
 * @method static \Hypervel\Http\Client\PendingRequest withoutTelescope()
 * @method static \Hypervel\Http\Client\PendingRequest withoutTrace()
 * @method static \Hypervel\Http\Client\PendingRequest withoutTracePropagation()
 * @method static \Hypervel\Http\Client\PendingRequest withoutVerifying()
 * @method static \Hypervel\Http\Client\PendingRequest withQueryParameters(array $parameters)
 * @method static \Hypervel\Http\Client\PendingRequest withRequestMiddleware(callable $middleware)
 * @method static \Hypervel\Http\Client\PendingRequest withResponseMiddleware(callable $middleware)
 * @method static \Hypervel\Http\Client\PendingRequest withTelescopeTags(array<int, string|\UnitEnum> $tags)
 * @method static \Hypervel\Http\Client\PendingRequest withToken(string $token, string $type = 'Bearer')
 * @method static \Hypervel\Http\Client\PendingRequest withTrace()
 * @method static \Hypervel\Http\Client\PendingRequest withUrlParameters(array $parameters = [])
 * @method static \Hypervel\Http\Client\PendingRequest withUserAgent(string|bool $userAgent)
 *
 * @see \Hypervel\Http\Client\Factory
 */
class Http extends Facade
{
    /**
     * Register a stub callable that will intercept requests and be able to return stub responses.
     *
     * Stubs persist on the HTTP factory for the worker lifetime.
     *
     * @param null|array<string, array<array-key, mixed>|callable|int|PromiseInterface|Response|string>|callable $callback
     */
    #[TestsOnly]
    public static function fake(array|callable|null $callback = null): Factory
    {
        return tap(static::getFacadeRoot(), function ($fake) use ($callback) {
            static::swap($fake->fake($callback));
        });
    }

    /**
     * Register a response sequence for the given URL pattern.
     *
     * The sequence and stub persist on the HTTP factory for the worker lifetime.
     */
    #[TestsOnly]
    public static function fakeSequence(string $urlPattern = '*'): ResponseSequence
    {
        $fake = tap(static::getFacadeRoot(), function ($fake) {
            static::swap($fake);
        });

        return $fake->fakeSequence($urlPattern);
    }

    /**
     * Indicate that an exception should be thrown if any request is not faked.
     *
     * The policy persists on the HTTP factory for the worker lifetime.
     */
    #[BootOrTestsOnly]
    public static function preventStrayRequests(bool $prevent = true): Factory
    {
        return tap(static::getFacadeRoot(), function ($fake) use ($prevent) {
            static::swap($fake->preventStrayRequests($prevent));
        });
    }

    /**
     * Stub the given URL using the given callback.
     *
     * The stub persists on the HTTP factory for the worker lifetime.
     *
     * @param array<array-key, mixed>|callable|int|PromiseInterface|Response|string $callback
     */
    #[TestsOnly]
    public static function stubUrl(string $url, array|callable|int|PromiseInterface|Response|string $callback): Factory
    {
        return tap(static::getFacadeRoot(), function ($fake) use ($url, $callback) {
            static::swap($fake->stubUrl($url, $callback));
        });
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return Factory::class;
    }
}
