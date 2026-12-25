<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use Closure;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use GuzzleHttp\TransferStats;
use GuzzleHttp\UriTemplate\UriTemplate;
use GuzzleHttp\Utils;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Http\Client\Concerns\MergesRequestOptions;
use Hypervel\Http\Client\Destinations\CurlCapabilities;
use Hypervel\Http\Client\Destinations\DestinationPolicy;
use Hypervel\Http\Client\Destinations\DestinationPolicyException;
use Hypervel\Http\Client\Destinations\DestinationResolutionException;
use Hypervel\Http\Client\Destinations\DisallowedDestinationException;
use Hypervel\Http\Client\Destinations\ProxyConnectionException;
use Hypervel\Http\Client\Destinations\ResolvedDestination;
use Hypervel\Http\Client\Events\ConnectionFailed;
use Hypervel\Http\Client\Events\RequestSending;
use Hypervel\Http\Client\Events\ResponseReceived;
use Hypervel\Http\Client\Guzzle\ReleaseIdleDatabaseConnections;
use Hypervel\Http\Client\RequestException as HttpRequestException;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use JsonSerializable;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\VarDumper\VarDumper;
use Throwable;
use UnitEnum;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_merge_recursive;
use function array_replace;
use function array_values;
use function call_user_func;
use function count;
use function dirname;
use function file_put_contents;
use function func_get_args;
use function func_num_args;
use function fwrite;
use function get_resource_id;
use function hrtime;
use function implode;
use function in_array;
use function ini_get;
use function is_array;
use function is_callable;
use function is_dir;
use function is_finite;
use function is_float;
use function is_nan;
use function is_null;
use function is_numeric;
use function is_object;
use function is_resource;
use function is_scalar;
use function is_string;
use function ltrim;
use function min;
use function parse_str;
use function rewind;
use function rtrim;
use function sprintf;
use function str_contains;
use function strcasecmp;
use function stream_get_meta_data;
use function stripos;
use function strlen;
use function substr;
use function trim;

/**
 * @template TAsync of bool = bool
 */
class PendingRequest implements Transient
{
    use Conditionable;
    use Macroable;
    use MergesRequestOptions;

    public const string DATA_OPTION = 'hypervel_data';

    public const string PRIOR_SENDS_OPTION = 'hypervel_prior_sends';

    public const string DESTINATION_POLICY_OPTION = 'hypervel_destination_policy';

    public const string TRACE_OPTION = 'hypervel_trace';

    public const string TRACE_PROPAGATION_OPTION = 'hypervel_trace_propagation';

    public const float DEFAULT_DESTINATION_RESOLUTION_TIMEOUT = 10.0;

    protected const string PREPARED_BODY_OPTION = 'hypervel_prepared_body';

    /**
     * The largest faked body write to a sink, matching cURL's default maximum write size.
     */
    protected const int STUB_SINK_CHUNK_SIZE = 16384;

    /**
     * The Guzzle client instance.
     */
    protected ?ClientInterface $client = null;

    /**
     * The Guzzle HTTP handler.
     *
     * @var callable
     */
    protected $handler;

    /**
     * The base URL for the request.
     */
    protected string $baseUrl = '';

    /**
     * The parameters that can be substituted into the URL.
     *
     * @var array<array-key, mixed>
     */
    protected array $urlParameters = [];

    /**
     * The request body format.
     */
    protected string $bodyFormat;

    /**
     * The raw body for the request.
     *
     * @var null|resource|StreamInterface|string
     */
    protected mixed $pendingBody = null;

    /**
     * The pending files for the request.
     *
     * @var list<array{name: string, contents: mixed, headers: array<string, mixed>, filename?: string}>
     */
    protected array $pendingFiles = [];

    /**
     * The streams wrapping attached multipart resources, keyed by resource ID.
     *
     * @var array<int, StreamInterface>
     */
    protected array $multipartStreams = [];

    /**
     * The request cookies.
     */
    protected CookieJar $cookies;

    /**
     * The transfer stats for the request.
     */
    protected ?TransferStats $transferStats = null;

    /**
     * The number of physical requests started during the current logical send.
     */
    protected int $sendCount = 0;

    /**
     * The request options.
     *
     * @var array<string, mixed>
     */
    protected array $options = [];

    /**
     * The factory-level options applied below connection and request options.
     *
     * @var array<string, mixed>
     */
    protected array $baseOptions = [];

    /**
     * A callback to run when throwing if a server or client error occurs.
     */
    protected ?Closure $throwCallback = null;

    /**
     * A callback to check if an exception should be thrown when a server or client error occurs.
     */
    protected ?Closure $throwIfCallback = null;

    /**
     * The number of times to try the request.
     *
     * @var int|list<float|int>
     */
    protected array|int $tries = 1;

    /**
     * The number of milliseconds to wait between retries.
     *
     * @var (Closure(int, Throwable): int)|int
     */
    protected Closure|int $retryDelay = 100;

    /**
     * Whether to throw an exception when all retries fail.
     */
    protected bool $retryThrow = true;

    /**
     * The callback that will determine if the request should be retried.
     *
     * @var null|(callable(null|Throwable, static, null|string): bool)
     */
    protected $retryWhenCallback;

    /**
     * The callbacks that should execute before the request is sent.
     *
     * @var Collection<int, callable>
     */
    protected Collection $beforeSendingCallbacks;

    /**
     * The callbacks that should execute after the response is built.
     *
     * @var Collection<int, callable(Response, null|Request): mixed>
     */
    protected Collection $afterResponseCallbacks;

    /**
     * The stub callables that will handle requests.
     *
     * @var null|Collection<array-key, callable>
     */
    protected ?Collection $stubCallbacks = null;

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
     * The middleware callables added by users that will handle requests.
     *
     * @var Collection<int, callable>
     */
    protected Collection $middleware;

    /**
     * Whether the requests should be asynchronous.
     *
     * @var TAsync
     */
    protected bool $async = false;

    /**
     * The attributes to track with the request.
     *
     * @var array<array-key, mixed>
     */
    protected array $attributes = [];

    /**
     * The pending request promise.
     */
    protected ?PromiseInterface $promise = null;

    /**
     * The sent request object, if a request has been made.
     */
    protected ?Request $request = null;

    /**
     * The current connection name for the pending request.
     */
    protected ?string $connection = null;

    /**
     * The current connection configuration for the pending request.
     *
     * @var null|array<string, mixed>
     */
    protected ?array $connectionConfig = null;

    protected ?HttpTransport $transport = null;

    /**
     * The length at which request exceptions will be truncated.
     */
    protected false|int|null $truncateExceptionsAt = null;

    /**
     * Create a new HTTP Client instance.
     *
     * @param array<int, callable> $middleware
     * @param array<string, mixed> $options
     */
    public function __construct(
        protected ?Factory $factory = null,
        array $middleware = [],
        #[SensitiveParameter]
        array $options = [],
    ) {
        $this->middleware = new Collection($middleware);
        $this->bodyFormat = 'json';
        $this->cookies = new CookieJar;

        $this->validateRequestOptions($options, 'global HTTP client options');

        $this->baseOptions = $this->mergeOptionLayers([
            'connect_timeout' => 10,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
            'http_errors' => false,
            'timeout' => 30,
        ], $options);

        // A bound callback would keep the request alive until cyclic garbage collection runs.
        $this->beforeSendingCallbacks = new Collection([
            static function (Request $request, #[SensitiveParameter] array $options, PendingRequest $pendingRequest): void {
                $pendingRequest->request = $request;
                $pendingRequest->cookies = $options['cookies'];

                $pendingRequest->dispatchRequestSendingEvent();
            },
        ]);

        $this->afterResponseCallbacks = new Collection;
    }

    /**
     * Set the base URL for the pending request.
     *
     * @return $this
     */
    public function baseUrl(string $url): static
    {
        $this->baseUrl = $url;

        return $this;
    }

    /**
     * Attach a raw body to the request.
     *
     * @param null|resource|StreamInterface|string|Stringable $content
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    public function withBody(mixed $content, ?string $contentType = 'application/json'): static
    {
        $this->bodyFormat('body');

        $content = $this->normalizeRequestOptionValue($content);

        $this->ensureValidRequestBody($content);

        $this->pendingBody = $content;

        if ($contentType !== null) {
            $this->contentType($contentType);
        }

        return $this;
    }

    /**
     * Indicate the request contains JSON.
     *
     * @return $this
     */
    public function asJson(): static
    {
        return $this->bodyFormat('json')->contentType('application/json');
    }

    /**
     * Indicate the request contains form parameters.
     *
     * @return $this
     */
    public function asForm(): static
    {
        return $this->bodyFormat('form_params')->contentType('application/x-www-form-urlencoded');
    }

    /**
     * Attach a file to the request.
     *
     * @param array<int, array<array-key, mixed>>|string $name
     * @param resource|string $contents
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function attach(
        array|string $name,
        $contents = '',
        ?string $filename = null,
        array $headers = []
    ): static {
        if (is_array($name)) {
            foreach ($name as $file) {
                $this->attach(...$file);
            }

            return $this;
        }

        $this->asMultipart();

        $file = [
            'name' => $name,
            'contents' => $contents,
            'headers' => $headers,
        ];

        if ($filename !== null) {
            $file['filename'] = $filename;
        }

        $this->pendingFiles[] = $file;

        return $this;
    }

    /**
     * Indicate the request is a multi-part form request.
     *
     * @return $this
     */
    public function asMultipart(): static
    {
        return $this->bodyFormat('multipart');
    }

    /**
     * Specify the body format of the request.
     *
     * @return $this
     */
    public function bodyFormat(string $format): static
    {
        $this->bodyFormat = $format;

        return $this;
    }

    /**
     * Set the given query parameters in the request URI.
     *
     * @param array<array-key, mixed> $parameters
     * @return $this
     */
    public function withQueryParameters(array $parameters): static
    {
        $this->options = array_merge_recursive($this->options, [
            'query' => $parameters,
        ]);

        return $this;
    }

    /**
     * Specify the request's content type.
     *
     * @return $this
     */
    public function contentType(string $contentType): static
    {
        $this->options['headers']['Content-Type'] = $contentType;

        return $this;
    }

    /**
     * Indicate that JSON should be returned by the server.
     *
     * @return $this
     */
    public function acceptJson(): static
    {
        return $this->accept('application/json');
    }

    /**
     * Indicate the type of content that should be returned by the server.
     *
     * @return $this
     */
    public function accept(string $contentType): static
    {
        return $this->withHeaders(['Accept' => $contentType]);
    }

    /**
     * Add the given headers to the request.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function withHeaders(#[SensitiveParameter] array $headers): static
    {
        $this->options = array_merge_recursive($this->options, [
            'headers' => $headers,
        ]);

        return $this;
    }

    /**
     * Add the given header to the request.
     *
     * @return $this
     */
    public function withHeader(string $name, #[SensitiveParameter] mixed $value): static
    {
        return $this->withHeaders([$name => $value]);
    }

    /**
     * Replace the given headers on the request.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function replaceHeaders(#[SensitiveParameter] array $headers): static
    {
        $this->options['headers'] = array_merge($this->options['headers'] ?? [], $headers);

        return $this;
    }

    /**
     * Specify the basic authentication username and password for the request.
     *
     * @return $this
     */
    public function withBasicAuth(string $username, #[SensitiveParameter] string $password): static
    {
        $this->options['auth'] = [$username, $password];

        return $this;
    }

    /**
     * Specify the digest authentication username and password for the request.
     *
     * @return $this
     */
    public function withDigestAuth(string $username, #[SensitiveParameter] string $password): static
    {
        $this->options['auth'] = [$username, $password, 'digest'];

        return $this;
    }

    // Laravel's withNtlmAuth() is omitted; built-in NTLM authentication is unsupported.

    /**
     * Specify an authorization token for the request.
     *
     * @return $this
     */
    public function withToken(#[SensitiveParameter] string $token, string $type = 'Bearer'): static
    {
        $this->options['headers']['Authorization'] = trim($type . ' ' . $token);

        return $this;
    }

    /**
     * Specify the user agent for the request.
     *
     * @return $this
     */
    public function withUserAgent(bool|string $userAgent): static
    {
        $this->options['headers']['User-Agent'] = trim((string) $userAgent);

        return $this;
    }

    /**
     * Specify the URL parameters that can be substituted into the request URL.
     *
     * @param array<array-key, mixed> $parameters
     * @return $this
     */
    public function withUrlParameters(array $parameters = []): static
    {
        // Replace by key so numeric template names such as {1} are not renumbered.
        $this->urlParameters = array_replace($this->urlParameters, $parameters);

        return $this;
    }

    /**
     * Specify a cookie and its attributes for the request.
     *
     * @return $this
     */
    public function withCookie(#[SensitiveParameter] SetCookie $cookie): static
    {
        if ($cookie->getDomain() === null) {
            throw new InvalidArgumentException('An outgoing cookie must have a domain.');
        }

        if (($error = $cookie->validate()) !== true) {
            throw new InvalidArgumentException('Invalid cookie: ' . $error);
        }

        $this->cookies->setCookie(clone $cookie);

        return $this;
    }

    /**
     * Specify the cookies that should be included with the request.
     *
     * @param array<array-key, mixed> $cookies
     * @return $this
     */
    public function withCookies(#[SensitiveParameter] array $cookies, string $domain): static
    {
        foreach (CookieJar::fromArray($cookies, $domain) as $cookie) {
            $this->cookies->setCookie($cookie);
        }

        return $this;
    }

    /**
     * Specify the maximum number of redirects to allow.
     *
     * @return $this
     */
    public function maxRedirects(int $max): static
    {
        // withoutRedirecting() and withOptions() may leave a boolean here,
        // which cannot be indexed to apply the per-request limit.
        if (! is_array($this->options['allow_redirects'] ?? null)) {
            $this->options['allow_redirects'] = [];
        }

        $this->options['allow_redirects']['max'] = $max;

        return $this;
    }

    /**
     * Indicate that redirects should not be followed.
     *
     * @return $this
     */
    public function withoutRedirecting(): static
    {
        $this->options['allow_redirects'] = false;

        return $this;
    }

    /**
     * Indicate that TLS certificates should not be verified.
     *
     * @return $this
     */
    public function withoutVerifying(): static
    {
        $this->options['verify'] = false;

        return $this;
    }

    /**
     * Restrict the request's destinations to those the given policy allows.
     *
     * The policy checks and pins every physical request, including each redirect,
     * to the addresses it vetted. Faked requests and clients supplied through
     * setClient() never reach it.
     *
     * @return $this
     */
    public function withDestinationPolicy(DestinationPolicy $policy): static
    {
        return $this->withOptions([self::DESTINATION_POLICY_OPTION => $policy]);
    }

    /**
     * Resolve and pin a destination within this request's timeout limits.
     *
     * Hostname pins use an isolated transport; literal addresses can reuse
     * connections. Disable automatic redirects and send the returned URI so
     * its hostname matches the pins.
     *
     * @internal
     */
    public function resolveDestination(DestinationPolicy $policy, string $url): ResolvedDestination
    {
        ConnectionResolver::releaseIdleConnections();

        [$destination, $options] = $this->resolveDestinationWithinTimeout($policy, $url, $this->getOptions());

        if ($destination->proxy !== null) {
            if ($destination->usesHttpsProxy()) {
                CurlCapabilities::ensureHttpsProxySupported($destination->resolvedHost, $destination->resolvedPort);
            }

            // The policy vetted the proxy, so its pins must route through that proxy.
            $options['proxy'] = $destination->proxy;
        }

        if (($pins = $destination->curlResolveOptions()) !== []) {
            $options['curl'] = $pins;
        }

        $this->withOptions($options);

        return $destination;
    }

    /**
     * Specify the path where the body of the response should be stored.
     *
     * @param resource|StreamInterface|string $to
     * @return $this
     */
    public function sink($to): static
    {
        $this->options['sink'] = $to;

        return $this;
    }

    /**
     * Specify the timeout (in seconds) for the request.
     *
     * @return $this
     */
    public function timeout(float|int $seconds): static
    {
        $this->options['timeout'] = $seconds;

        return $this;
    }

    /**
     * Specify the connect timeout (in seconds) for the request.
     *
     * @return $this
     */
    public function connectTimeout(float|int $seconds): static
    {
        $this->options['connect_timeout'] = $seconds;

        return $this;
    }

    /**
     * Specify the number of times the request should be attempted.
     *
     * @param int|list<float|int> $times
     * @param (Closure(int, Throwable): int)|int $sleepMilliseconds
     * @param null|(callable(null|Throwable, static, null|string): bool) $when
     * @return $this
     */
    public function retry(
        array|int $times,
        Closure|int $sleepMilliseconds = 0,
        ?callable $when = null,
        bool $throw = true
    ): static {
        $this->tries = $times;
        $this->retryDelay = $sleepMilliseconds;
        // @phpstan-ignore assign.propertyType (@TODO: Remove once PHPStan preserves nullable parameters in nullable closures.)
        $this->retryWhenCallback = $when;
        $this->retryThrow = $throw;

        return $this;
    }

    /**
     * Replace the specified options on the request.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function withOptions(#[SensitiveParameter] array $options): static
    {
        $this->validateRequestOptions($options, 'fluent HTTP request options');
        $this->options = $this->mergeOptionLayers($this->options, $options);

        return $this;
    }

    /**
     * Add new middleware the client handler stack.
     *
     * @return $this
     */
    public function withMiddleware(callable $middleware): static
    {
        $this->middleware->push($middleware);

        return $this;
    }

    /**
     * Prepend new middleware to the client handler stack.
     *
     * @return $this
     */
    public function prependMiddleware(callable $middleware): static
    {
        $this->middleware->prepend($middleware);

        return $this;
    }

    /**
     * Add new request middleware the client handler stack.
     *
     * @return $this
     */
    public function withRequestMiddleware(callable $middleware): static
    {
        $this->middleware->push(Middleware::mapRequest($middleware));

        return $this;
    }

    /**
     * Add new response middleware the client handler stack.
     *
     * @return $this
     */
    public function withResponseMiddleware(callable $middleware): static
    {
        $this->middleware->push(Middleware::mapResponse($middleware));

        return $this;
    }

    /**
     * Set arbitrary attributes to store with the request.
     *
     * @param array<array-key, mixed> $attributes
     * @return $this
     */
    public function withAttributes(array $attributes): static
    {
        $this->attributes = array_merge_recursive($this->attributes, $attributes);

        return $this;
    }

    /**
     * Get the attributes stored with the request.
     *
     * @return array<array-key, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * Indicate that Telescope should not record this request.
     *
     * @return $this
     */
    public function withoutTelescope(): static
    {
        return $this->withOptions(['telescope_enabled' => false]);
    }

    /**
     * Add Telescope tags to this request.
     *
     * @param array<int, string|UnitEnum> $tags
     * @return $this
     */
    public function withTelescopeTags(array $tags): static
    {
        return $this->withOptions(['telescope_tags' => $tags]);
    }

    /**
     * Indicate that OpenTelemetry should trace this request.
     *
     * @return $this
     */
    public function withTrace(): static
    {
        return $this->withOptions([self::TRACE_OPTION => true]);
    }

    /**
     * Indicate that OpenTelemetry should not trace this request.
     *
     * @return $this
     */
    public function withoutTrace(): static
    {
        return $this->withOptions([self::TRACE_OPTION => false]);
    }

    /**
     * Indicate that trace context should not be automatically added to this request.
     *
     * The request may still be traced locally.
     *
     * @return $this
     */
    public function withoutTracePropagation(): static
    {
        return $this->withOptions([self::TRACE_PROPAGATION_OPTION => false]);
    }

    /**
     * Add a new "before sending" callback to the request.
     *
     * @return $this
     */
    public function beforeSending(callable $callback): static
    {
        $this->beforeSendingCallbacks[] = $callback;

        return $this;
    }

    /**
     * Add a new callback to execute after the response is built.
     *
     * @param callable(Response, null|Request): mixed $callback
     * @return $this
     */
    public function afterResponse(callable $callback): static
    {
        $this->afterResponseCallbacks[] = $callback;

        return $this;
    }

    /**
     * Throw an exception if a server or client error occurs.
     *
     * @param null|(callable(Response, HttpRequestException): mixed) $callback
     * @return $this
     */
    public function throw(?callable $callback = null): static
    {
        $this->throwCallback = $callback === null ? static fn (): null => null : $callback(...);

        return $this;
    }

    /**
     * Throw an exception if a server or client error occurred and the given condition evaluates to true.
     *
     * @param null|(callable(Response, HttpRequestException): mixed) $callback
     * @return $this
     */
    public function throwIf(bool|callable $condition, ?callable $callback = null): static
    {
        if (is_callable($condition)) {
            $this->throwIfCallback = $condition(...);
        }

        return $condition ? $this->throw($callback) : $this;
    }

    /**
     * Throw an exception if a server or client error occurred and the given condition evaluates to false.
     *
     * @param null|(callable(Response, HttpRequestException): mixed) $callback
     * @return $this
     */
    public function throwUnless(bool|callable $condition, ?callable $callback = null): static
    {
        if (is_callable($condition)) {
            return $this->throwIf(static fn (Response $response): bool => ! $condition($response), $callback);
        }

        return $this->throwIf(! $condition, $callback);
    }

    /**
     * Dump the request before sending.
     *
     * @return $this
     */
    public function dump(): static
    {
        $values = func_get_args();

        return $this->beforeSending(static function (Request $request, #[SensitiveParameter] array $options) use ($values): void {
            foreach (array_merge($values, [$request, $options]) as $value) {
                VarDumper::dump($value);
            }
        });
    }

    /**
     * Dump the request before sending and end the script.
     *
     * @return $this
     */
    public function dd(): static
    {
        $values = func_get_args();

        return $this->beforeSending(static function (Request $request, #[SensitiveParameter] array $options) use ($values): never {
            foreach (array_merge($values, [$request, $options]) as $value) {
                VarDumper::dump($value);
            }

            exit(1);
        });
    }

    /**
     * Issue a GET request to the given URL.
     *
     * @param null|array<array-key, mixed>|Arrayable|JsonSerializable|string $query
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function get(string $url, Arrayable|array|JsonSerializable|string|null $query = null): PromiseInterface|Response
    {
        return $this->send(
            'GET',
            $url,
            func_num_args() === 1 ? [] : [
                'query' => $query,
            ]
        );
    }

    /**
     * Issue a HEAD request to the given URL.
     *
     * @param null|array<array-key, mixed>|Arrayable|JsonSerializable|string $query
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function head(string $url, Arrayable|array|JsonSerializable|string|null $query = null): PromiseInterface|Response
    {
        return $this->send(
            'HEAD',
            $url,
            func_num_args() === 1 ? [] : [
                'query' => $query,
            ]
        );
    }

    /**
     * Issue a QUERY request to the given URL.
     *
     * @param array<array-key, mixed>|Arrayable|JsonSerializable $data
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function query(string $url, Arrayable|array|JsonSerializable $data = []): PromiseInterface|Response
    {
        return $this->send('QUERY', $url, [
            $this->bodyFormat => $data,
        ]);
    }

    /**
     * Issue a POST request to the given URL.
     *
     * @param array<array-key, mixed>|Arrayable|JsonSerializable $data
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function post(string $url, Arrayable|array|JsonSerializable $data = []): PromiseInterface|Response
    {
        return $this->send('POST', $url, [
            $this->bodyFormat => $data,
        ]);
    }

    /**
     * Issue a PATCH request to the given URL.
     *
     * @param array<array-key, mixed>|Arrayable|JsonSerializable $data
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function patch(string $url, Arrayable|array|JsonSerializable $data = []): PromiseInterface|Response
    {
        return $this->send('PATCH', $url, [
            $this->bodyFormat => $data,
        ]);
    }

    /**
     * Issue a PUT request to the given URL.
     *
     * @param array<array-key, mixed>|Arrayable|JsonSerializable $data
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function put(string $url, Arrayable|array|JsonSerializable $data = []): PromiseInterface|Response
    {
        return $this->send('PUT', $url, [
            $this->bodyFormat => $data,
        ]);
    }

    /**
     * Issue a DELETE request to the given URL.
     *
     * @param array<array-key, mixed>|Arrayable|JsonSerializable $data
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     * @throws InvalidArgumentException
     */
    public function delete(string $url, Arrayable|array|JsonSerializable $data = []): PromiseInterface|Response
    {
        return $this->send(
            'DELETE',
            $url,
            empty($data) ? [] : [
                $this->bodyFormat => $data,
            ]
        );
    }

    /*
     * Laravel's pool() and batch() APIs are intentionally not ported.
     * Use coroutine-native parallel(), Parallel, or defer instead.
     */

    /**
     * Send the request to the given URL.
     *
     * @param array<string, mixed> $options
     * @phpstan-return (TAsync is false ? Response : PromiseInterface)
     *
     * @throws Exception
     * @throws ConnectionException|Throwable
     * @throws InvalidArgumentException
     */
    public function send(string $method, string $url, #[SensitiveParameter] array $options = []): PromiseInterface|Response
    {
        if (! Str::startsWith($url, ['http://', 'https://'])) {
            $url = ltrim(rtrim($this->baseUrl, '/') . '/' . ltrim($url, '/'), '/');
        }

        $url = $this->expandUrlParameters($url);

        $options = $this->parseHttpOptions($options);

        $this->sendCount = 0;

        [$this->pendingBody, $this->pendingFiles] = [null, []];

        if ($this->async) {
            $this->ensureAsyncTransport();

            return $this->makePromise($method, $url, $options);
        }

        $shouldRetry = null;

        return retry($this->tries, function ($attempt) use ($method, $url, $options, &$shouldRetry) {
            try {
                return tap(
                    // @phpstan-ignore argument.type (a synchronous request returns a response)
                    $this->newResponse($this->sendRequest($method, $url, $options)),
                    function (&$response) use ($attempt, &$shouldRetry) {
                        $this->populateResponse($response);

                        $this->dispatchResponseReceivedEvent($response);

                        $response = $this->runAfterResponseCallbacks($response);

                        if ($response->successful()) {
                            return;
                        }

                        // A caller-supplied client bypasses the middleware that captures the request.
                        try {
                            $shouldRetry = $this->retryWhenCallback === null || $this->shouldRetry($response->toException());
                        } catch (Exception $exception) {
                            $shouldRetry = false;

                            throw $exception;
                        }

                        if ($this->throwCallback
                            && ($this->throwIfCallback === null
                                || call_user_func($this->throwIfCallback, $response))) {
                            $response->throw($this->throwCallback);
                        }

                        $potentialTries = is_array($this->tries)
                            ? count($this->tries) + 1
                            : $this->tries;

                        if ($attempt < $potentialTries && $shouldRetry) {
                            $response->throw();
                        }

                        if ($potentialTries > 1 && $this->retryThrow) {
                            $response->throw();
                        }
                    }
                );
            } catch (TransferException $e) {
                // Guzzle wraps failures raised by transport callbacks.
                if (($previous = $e->getPrevious()) !== null && Coroutine::causedByCancellation($previous)) {
                    throw $previous;
                }

                if (($response = $this->responseFromException($e)) !== null) {
                    $this->marshalTransportExceptionWithResponse($e, $response);
                } else {
                    $this->marshalTransportException($e);
                }
            }
        }, $this->retryDelay, function ($exception) use (&$shouldRetry) {
            $result = $shouldRetry ?? $this->shouldRetry($exception); // @phpstan-ignore nullCoalesce.variable ($shouldRetry is set by the retry callback closure via shared &$ref)

            $shouldRetry = null;

            return $result;
        });
    }

    /**
     * Exclude policy and transport refusals before consulting the retry callback.
     */
    private function shouldRetry(?Throwable $exception): bool
    {
        if ($exception instanceof DisallowedDestinationException || $exception instanceof DestinationPolicyException
            || $exception instanceof UnsupportedTransportException) {
            return false;
        }

        return $this->retryWhenCallback === null || ($this->retryWhenCallback)(
            $exception,
            $this,
            $this->request?->toPsrRequest()->getMethod()
        );
    }

    /**
     * Substitute the URL parameters in the given URL.
     */
    protected function expandUrlParameters(string $url): string
    {
        if ($this->urlParameters === [] || ! str_contains($url, '{')) {
            return $url;
        }

        return UriTemplate::expand($url, $this->urlParameters);
    }

    /**
     * Parse the given HTTP options and set the appropriate additional options.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function parseHttpOptions(#[SensitiveParameter] array $options): array
    {
        if (isset($options[$this->bodyFormat])) {
            if ($this->bodyFormat === 'multipart') {
                $data = $options[$this->bodyFormat];

                if ($data instanceof JsonSerializable) {
                    $data = $data->jsonSerialize();
                } elseif ($data instanceof Arrayable) {
                    $data = $data->toArray();
                }

                if (! is_array($data)) {
                    throw new InvalidArgumentException('HTTP multipart data must resolve to an array.');
                }

                $options[$this->bodyFormat] = $this->parseMultipartBodyFormat($data);
            } elseif ($this->bodyFormat === 'body') {
                $options[$this->bodyFormat] = $this->pendingBody;
            }

            if (is_array($options[$this->bodyFormat])) {
                $options[$this->bodyFormat] = array_merge(
                    $options[$this->bodyFormat],
                    $this->pendingFiles
                );
            }
        } elseif ($this->bodyFormat === 'body') {
            // Other formats have no pending body; planting null would erase a payload from an earlier option layer.
            $options[$this->bodyFormat] = $this->pendingBody;
        }

        return (new Collection($options))
            ->map(function (mixed $value, int|string $key): mixed {
                if (($key === 'json' && $value instanceof JsonSerializable) || $key === 'on_stats') {
                    return $value;
                }

                return $value instanceof Arrayable ? $value->toArray() : $value;
            })
            ->all();
    }

    /**
     * Parse multi-part form data.
     *
     * @param array<array-key, mixed> $data
     * @return list<array<array-key, mixed>>
     */
    protected function parseMultipartBodyFormat(array $data): array
    {
        return (new Collection($data))
            ->map(function ($value, $key) {
                // If the array has 'name' and 'contents' keys, it's already formatted for multipart...
                if (is_array($value) && isset($value['name'], $value['contents'])) {
                    return $value;
                }

                return ['name' => $key, 'contents' => $value];
            })
            ->values()
            ->all();
    }

    /**
     * Wrap the multipart stream resources in PSR-7 streams so they are not closed between retry attempts.
     *
     * @param array<array-key, mixed> $multipart
     * @return array<array-key, mixed>
     */
    protected function wrapMultipartStreams(array $multipart): array
    {
        $streams = [];

        $multipart = array_map(function ($part) use (&$streams) {
            if (is_array($part) && isset($part['contents']) && is_resource($part['contents'])) {
                $id = get_resource_id($part['contents']);

                // Every attempt merges the option layers again, so reuse one stream per resource;
                // a discarded stream would close the resource. A fresh part never writes through
                // a reference in the caller's data.
                $streams[$id] = $this->multipartStreams[$id] ?? Psr7Utils::streamFor($part['contents']);
                $part = [...$part, 'contents' => $streams[$id]];
            }

            return $part;
        }, $multipart);

        // Keep only the current parts' streams, so a reused request releases earlier uploads.
        $this->multipartStreams = $streams;

        return $multipart;
    }

    /**
     * Rewind the seekable multipart streams so each attempt contains the full part contents.
     *
     * @param array<string, mixed> $options
     */
    protected function rewindMultipartStreams(#[SensitiveParameter] array $options): void
    {
        if (! is_array($options['multipart'] ?? null)) {
            return;
        }

        foreach ($options['multipart'] as $part) {
            $contents = is_array($part) ? ($part['contents'] ?? null) : null;

            if ($contents instanceof StreamInterface && $contents->isSeekable()) {
                $contents->rewind();
            }
        }
    }

    /**
     * Send an asynchronous request to the given URL.
     *
     * @param array<string, mixed> $options
     *
     * @throws Exception
     */
    protected function makePromise(string $method, string $url, #[SensitiveParameter] array $options = [], int $attempt = 1): PromiseInterface
    {
        return $this->promise = $this->sendRequest($method, $url, $options)
            // @phpstan-ignore method.notFound (an asynchronous request returns a promise)
            ->then(function (ResponseInterface $message) {
                $response = $this->newResponse($message);

                $this->populateResponse($response);
                $this->dispatchResponseReceivedEvent($response);

                return $this->runAfterResponseCallbacks($response);
            })
            ->otherwise(function (Throwable $e) {
                if ($e instanceof TransferException && ($previous = $e->getPrevious()) !== null && Coroutine::causedByCancellation($previous)) {
                    throw $previous;
                }

                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                if ($e instanceof StrayRequestException) {
                    throw $e;
                }

                if (($response = $this->responseFromException($e)) !== null) {
                    return $this->marshalAsyncTransportExceptionWithResponse($e, $response);
                }

                if ($e instanceof TransferException) {
                    $exception = new ConnectionException($e->getMessage(), 0, $e);

                    $this->dispatchConnectionFailedEvent(
                        (new Request($e->getRequest()))->setRequestAttributes($this->attributes),
                        $exception
                    );

                    return $exception;
                }

                return $e;
            })
            ->then(
                function (Response|Throwable $response) use (
                    $method,
                    $url,
                    $options,
                    $attempt
                ) {
                    return $this->handlePromiseResponse($response, $method, $url, $options, $attempt);
                }
            );
    }

    /**
     * Handle the response of an asynchronous request.
     *
     * @param array<string, mixed> $options
     *
     * @throws Exception
     */
    protected function handlePromiseResponse(
        Response|Throwable $response,
        string $method,
        string $url,
        #[SensitiveParameter]
        array $options,
        int $attempt
    ): mixed {
        if ($response instanceof Response && $response->successful()) {
            return $response;
        }

        try {
            $exception = $response instanceof Response ? $response->toException() : $response;

            $shouldRetry = $this->shouldRetry($exception);
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return $exception;
        }

        // Non-error responses have no exception to retry, just as on the synchronous path.
        if ($exception !== null && $attempt < $this->getMaximumAttempts() && $shouldRetry) {
            $options['delay'] = $this->retryDelayInMilliseconds($attempt, $exception);

            return $this->makePromise($method, $url, $options, $attempt + 1);
        }

        if ($response instanceof Response
            && $this->throwCallback
            && ($this->throwIfCallback === null || call_user_func($this->throwIfCallback, $response))) {
            try {
                $response->throw($this->throwCallback);
            } catch (Exception $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }

                return $exception;
            }
        }

        if ($this->getMaximumAttempts() > 1 && $this->retryThrow) {
            return $exception ?? $response;
        }

        return $response;
    }

    /**
     * Get the maximum number of attempts for the request.
     */
    protected function getMaximumAttempts(): int
    {
        return is_array($this->tries)
            ? count($this->tries) + 1
            : $this->tries;
    }

    /**
     * Get the delay in milliseconds before the next retry attempt.
     */
    protected function retryDelayInMilliseconds(int $attempt, Throwable $exception): int|float
    {
        if (is_array($this->tries)) {
            return $this->tries[$attempt - 1] ?? 0;
        }

        return $this->retryDelay instanceof Closure
            ? ($this->retryDelay)($attempt, $exception)
            : $this->retryDelay;
    }

    /**
     * Send a request either synchronously or asynchronously.
     *
     * @param array<string, mixed> $options
     *
     * @throws Exception
     */
    protected function sendRequest(string $method, string $url, #[SensitiveParameter] array $options = []): PromiseInterface|ResponseInterface
    {
        // A custom client can bypass request capture and statistics on any attempt.
        $this->request = null;
        $this->transferStats = null;

        $clientMethod = $this->async ? 'requestAsync' : 'request';

        $mergedOptions = $this->mergeOptions([self::PRIOR_SENDS_OPTION => $this->sendCount], $options);

        // A send-level callback must not replace the collector. Leave invalid callbacks for Guzzle to reject.
        $onStats = $mergedOptions['on_stats'] ?? null;
        if ($onStats === null || is_callable($onStats)) {
            $mergedOptions['on_stats'] = function (TransferStats $stats) use ($onStats): void {
                $result = $onStats === null ? null : $onStats($stats);
                $this->transferStats = $result instanceof TransferStats ? $result : $stats;
            };
        }

        // Parts can come from any option layer, and every attempt must send them from the start.
        // Guzzle's transports rewind the whole body anyway, so this also matches fakes to them.
        if (is_array($mergedOptions['multipart'] ?? null)) {
            $mergedOptions['multipart'] = $this->wrapMultipartStreams($mergedOptions['multipart']);

            $this->rewindMultipartStreams($mergedOptions);
        } else {
            $this->multipartStreams = [];
        }

        // The logical data describes the payload from every layer, before it is normalized for Guzzle.
        $data = $this->bodyFormat !== 'body' && ! array_key_exists('body', $mergedOptions)
            ? $this->parseRequestData($method, $url, $mergedOptions)
            : null;

        $mergedOptions = $this->normalizeRequestOptions($mergedOptions);

        if ($data !== null) {
            $mergedOptions[self::DATA_OPTION] = $data;
        }

        // Guzzle adds the multipart Content-Type, with the body's boundary, only when none is set. A content type
        // without a boundary, such as one from asJson() or a connection default, cannot describe the body.
        if (isset($mergedOptions['multipart']) && is_array($mergedOptions['headers'] ?? null)) {
            $mergedOptions['headers'] = array_filter(
                $mergedOptions['headers'],
                static fn (array|string $value, string $name): bool => strcasecmp($name, 'Content-Type') !== 0
                    || stripos(implode(', ', (array) $value), 'boundary=') !== false,
                ARRAY_FILTER_USE_BOTH,
            );
        }

        return $this->buildClient()->{$clientMethod}($method, $url, $mergedOptions);
    }

    /**
     * Get the request data as an array so that we can attach it to the request for convenient assertions.
     *
     * @param array<string, mixed> $options
     * @return array<array-key, mixed>
     */
    protected function parseRequestData(string $method, string $url, #[SensitiveParameter] array $options): array
    {
        if ($this->bodyFormat === 'body') {
            return [];
        }

        // Describe the body Guzzle sends, even when raw options bypass the body format. Guzzle prepares
        // form_params, multipart and then json, and the last one wins.
        $format = match (true) {
            isset($options['json']) => 'json',
            isset($options['multipart']) => 'multipart',
            isset($options['form_params']) => 'form_params',
            default => null,
        };

        if ($format === 'multipart') {
            return is_array($options['multipart']) ? $this->normalizeMultipartOption($options['multipart']) : [];
        }

        $data = $this->normalizeStructuredDataValue($format === null ? $options['query'] ?? [] : $options[$format]);

        $urlString = (new Stringable($url));

        if ($format === null && empty($data) && in_array($method, ['GET', 'HEAD'], true) && $urlString->contains('?')) {
            $data = (string) $urlString->after('?');
        }

        if (is_string($data)) {
            parse_str($data, $data);
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Normalize the given request options.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeRequestOptions(#[SensitiveParameter] array $options): array
    {
        foreach ($options as $key => $value) {
            if ($key === 'headers' && is_array($value)) {
                $options[$key] = $this->normalizeHeaderValues($value);

                continue;
            }

            if ($key === 'query') {
                $options[$key] = $this->normalizeQuery($value);

                if (is_array($options[$key])) {
                    $options[$key] = $this->normalizeNonFiniteFloatValues($options[$key]);
                }

                continue;
            }

            if ($key === 'form_params') {
                // An explicit null clears form data from earlier option layers; a value that
                // only becomes null during normalization is invalid.
                if ($value === null) {
                    continue;
                }

                $options[$key] = $this->normalizeStructuredDataValue($value);

                if (! is_array($options[$key])) {
                    throw new InvalidArgumentException('HTTP form data must resolve to an array.');
                }

                $options[$key] = $this->normalizeNonFiniteFloatValues($options[$key]);

                continue;
            }

            if ($key === 'multipart' && is_array($value)) {
                $options[$key] = $this->normalizeMultipartOption($value);

                continue;
            }

            if ($key === 'body') {
                $options[$key] = $this->normalizeRequestOptionValue($value);

                $this->ensureValidRequestBody($options[$key]);

                continue;
            }

            $options[$key] = $this->normalizeRequestOptionValue($value);
        }

        return $options;
    }

    /**
     * Normalize the given header values.
     *
     * @param array<array-key, mixed> $headers
     * @return array<string, array<array-key, string>|string>
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeHeaderValues(#[SensitiveParameter] array $headers): array
    {
        $normalized = [];

        // A fresh array never writes through, or keeps, references in the caller's data.
        foreach ($headers as $name => $value) {
            if (! is_string($name)) {
                throw new InvalidArgumentException('HTTP header names must be strings.');
            }

            $normalized[$name] = $this->normalizeHeaderValue($value);
        }

        return $normalized;
    }

    /**
     * Normalize the given header value.
     *
     * @return array<array-key, string>|string
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeHeaderValue(#[SensitiveParameter] mixed $value): string|array
    {
        if (is_array($value)) {
            if ($value === []) {
                return '';
            }

            $normalized = [];

            // A fresh array never writes through, or keeps, references in the caller's data.
            foreach ($value as $key => $item) {
                $normalized[$key] = match (true) {
                    $item === null => '',
                    is_scalar($item) => $this->normalizeScalarString($item),
                    $item instanceof Stringable => $item->toString(),
                    default => throw new InvalidArgumentException('HTTP header values must be scalar, null, Hypervel Stringable, or arrays of scalar, null, or Hypervel Stringable values.'),
                };
            }

            return $normalized;
        }

        return match (true) {
            $value === null => '',
            is_scalar($value) => $this->normalizeScalarString($value),
            $value instanceof Stringable => $value->toString(),
            default => throw new InvalidArgumentException('HTTP header values must be scalar, null, Hypervel Stringable, or arrays of scalar, null, or Hypervel Stringable values.'),
        };
    }

    /**
     * Normalize non-finite floats within a nested array.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    protected function normalizeNonFiniteFloatValues(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->normalizeNonFiniteFloatValues($value);
            } elseif (is_float($value) && ! is_finite($value)) {
                $values[$key] = $this->normalizeScalarString($value);
            }
        }

        return $values;
    }

    /**
     * Normalize the given multipart option.
     *
     * @param array<array-key, mixed> $multipart
     * @return array<array-key, mixed>
     */
    protected function normalizeMultipartOption(array $multipart): array
    {
        $normalized = [];

        // Fresh arrays never write through, or keep, references in the caller's data.
        foreach ($multipart as $index => $part) {
            if (! is_array($part)) {
                $normalized[$index] = $this->normalizeRequestOptionValue($part);

                continue;
            }

            $normalizedPart = [];

            foreach ($part as $key => $value) {
                if ($key === 'headers' && is_array($value)) {
                    $normalizedPart[$key] = $value;

                    continue;
                }

                $normalizedPart[$key] = $this->normalizeStructuredDataValue($value);

                if ($key === 'contents') {
                    if (is_array($normalizedPart[$key])) {
                        $normalizedPart[$key] = $this->normalizeNonFiniteFloatValues($normalizedPart[$key]);
                    } elseif (is_float($normalizedPart[$key]) && ! is_finite($normalizedPart[$key])) {
                        $normalizedPart[$key] = $this->normalizeScalarString($normalizedPart[$key]);
                    }
                }
            }

            $normalized[$index] = $normalizedPart;
        }

        return $this->normalizeMultipartHeaders($normalized);
    }

    /**
     * Normalize the given multipart headers.
     *
     * @param array<array-key, mixed> $multipart
     * @return array<array-key, mixed>
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeMultipartHeaders(array $multipart): array
    {
        foreach ($multipart as $index => $part) {
            if (is_array($part) && isset($part['headers']) && is_array($part['headers'])) {
                $headers = [];

                // A fresh array never writes through, or keeps, references in the caller's data.
                foreach ($part['headers'] as $name => $value) {
                    $headers[$name] = match (true) {
                        $value === [] => '',
                        $value === null => '',
                        is_scalar($value) => $this->normalizeScalarString($value),
                        $value instanceof Stringable => $value->toString(),
                        default => throw new InvalidArgumentException('Multipart header values must be scalar, null, or Hypervel Stringable.'),
                    };
                }

                $multipart[$index]['headers'] = $headers;
            }
        }

        return $multipart;
    }

    /**
     * Normalize the given request option value.
     */
    protected function normalizeRequestOptionValue(#[SensitiveParameter] mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];

            // A fresh array never writes through, or keeps, references in the caller's data.
            foreach ($value as $key => $item) {
                $normalized[$key] = is_array($item) || is_object($item)
                    ? $this->normalizeRequestOptionValue($item)
                    : $item;
            }

            return $normalized;
        }

        return match (true) {
            $value instanceof Stringable => $value->toString(),
            $value instanceof JsonSerializable => $value,
            $value instanceof Arrayable => $this->normalizeRequestOptionValue($value->toArray()),
            default => $value,
        };
    }

    /**
     * Normalize a query supplied to a GET request.
     *
     * @return null|array<array-key, mixed>|string
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeQuery(mixed $query): array|string|null
    {
        $query = $this->normalizeStructuredDataValue($query);

        if (! is_array($query) && ! is_string($query) && $query !== null) {
            throw new InvalidArgumentException('HTTP query data must resolve to an array, string, or null.');
        }

        return $query;
    }

    /**
     * Normalize nested structured data values.
     */
    protected function normalizeStructuredDataValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $normalized = [];

            // A fresh array never writes through, or keeps, references in the caller's data.
            foreach ($value as $key => $item) {
                $normalized[$key] = is_array($item) || is_object($item)
                    ? $this->normalizeStructuredDataValue($item)
                    : $item;
            }

            return $normalized;
        }

        return match (true) {
            $value instanceof Stringable => $value->toString(),
            $value instanceof JsonSerializable => $this->normalizeStructuredDataValue($value->jsonSerialize()),
            $value instanceof Arrayable => $this->normalizeStructuredDataValue($value->toArray()),
            default => $value,
        };
    }

    /**
     * Normalize a scalar to a string without triggering PHP 8.5 non-finite float warnings.
     */
    protected function normalizeScalarString(bool|float|int|string $value): string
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
     * Ensure the given request body can be passed to Guzzle.
     *
     * @throws InvalidArgumentException
     */
    protected function ensureValidRequestBody(mixed $body): void
    {
        if (! is_string($body) && ! is_null($body) && ! is_resource($body) && ! $body instanceof StreamInterface) {
            throw new InvalidArgumentException('HTTP request body must be a string, resource, Psr\Http\Message\StreamInterface, or null.');
        }
    }

    /**
     * Populate the given response with additional data.
     */
    protected function populateResponse(Response $response): Response
    {
        $response->cookies = $this->cookies;

        $response->transferStats = $this->transferStats;

        return $response;
    }

    /**
     * Build the Guzzle client.
     */
    public function buildClient(): ClientInterface
    {
        return $this->client ?? $this->createClient($this->buildHandlerStack());
    }

    /**
     * Create a new Guzzle client.
     *
     * @param HandlerStack<*> $handlerStack
     */
    public function createClient(HandlerStack $handlerStack): ClientInterface
    {
        return $this->factory?->createClient($handlerStack, $this->cookies) ?? new Client([
            'handler' => $handlerStack,
            'cookies' => $this->cookies,
        ]);
    }

    /**
     * Build the Guzzle client handler stack.
     *
     * @return HandlerStack<callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>>
     */
    public function buildHandlerStack(): HandlerStack
    {
        if ($this->async) {
            $this->ensureAsyncTransport();
        }

        $handler = $this->handler;

        if ($handler === null && $this->transport !== null) {
            $handler = $this->factory?->getTransportHandler($this->transport, $this->connection);
            if ($handler === null && $this->transport === HttpTransport::Swoole) {
                $handler = new SwooleHandler(0);
            }
        } elseif ($handler === null && $this->factory !== null) {
            $handler = $this->connection !== null
                ? $this->factory->getConnectionHandler($this->connection)
                : $this->factory->getDefaultHandler();
        }

        $handler ??= CurlStreamingHandler::wrap(Utils::chooseHandler());

        $stack = $this->pushHandlers(HandlerStack::create($handler));

        if ($handler instanceof SwooleHandler) {
            $stack->before('destination_policy', static fn (callable $next): Closure => static function (RequestInterface $request, #[SensitiveParameter] array $options) use ($next): PromiseInterface {
                if (isset($options[self::DESTINATION_POLICY_OPTION])) {
                    throw new UnsupportedTransportException('destination policy');
                }
                if (isset($options['curl'][CURLOPT_RESOLVE])) {
                    throw new UnsupportedTransportException('CURLOPT_RESOLVE');
                }

                return $next($request, $options);
            });
        } elseif ($this->handler === null) {
            $allowUrlFopen = (bool) ini_get('allow_url_fopen');

            $stack->before('destination_policy', fn (callable $handler): Closure => function (RequestInterface $request, #[SensitiveParameter] array $options) use ($handler, $allowUrlFopen): PromiseInterface {
                if (isset($options[self::DESTINATION_POLICY_OPTION])) {
                    return $handler($request, $options);
                }

                if (! $allowUrlFopen && ($options['stream'] ?? false) && ! CurlStreamingHandler::supports($options)) {
                    throw new RuntimeException('Streaming responses require allow_url_fopen when using the default HTTP handler.');
                }

                // Real-host DNS pins must not survive in another request's shared transport.
                if (isset($options['curl'][CURLOPT_RESOLVE])) {
                    $handler = $this->newIsolatedHandler();
                }

                return $handler($request, $options);
            });
        }

        return $stack;
    }

    /**
     * Reject native asynchronous requests before constructing a promise or a stack.
     */
    private function ensureAsyncTransport(): void
    {
        if ($this->usesSwooleTransport()) {
            throw new UnsupportedTransportException('async');
        }
    }

    /**
     * Create a request-owned transport for destination pinning.
     */
    protected function newIsolatedHandler(): callable
    {
        return $this->factory?->newIsolatedHandler($this->connection)
            ?? CurlStreamingHandler::wrap(Utils::chooseHandler());
    }

    /**
     * Add the necessary handlers to the given handler stack.
     *
     * @param HandlerStack<callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>> $handlerStack
     * @return HandlerStack<callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>>
     */
    public function pushHandlers(HandlerStack $handlerStack): HandlerStack
    {
        return tap($handlerStack, function ($stack) {
            $stack->remove('prepare_body');

            if ($this->middleware->isNotEmpty()) {
                // Only middleware can replace the prepared body before callbacks run.
                $stack->push($this->buildPreparedBodyHandler());
            }

            $this->middleware->each(function ($middleware) use ($stack) {
                $stack->push($middleware);
            });

            $stack->push($this->buildBeforeSendingHandler());
            $stack->push(Middleware::prepareBody(), 'prepare_body');
            $stack->push($this->buildRecorderHandler());
            $stack->push($this->buildStubHandler());
            $stack->push($this->buildDatabaseReleaseHandler());
            // Innermost, so it vets every physical request (each redirect included) and never sees faked ones.
            $stack->push($this->buildDestinationPolicyHandler(), 'destination_policy');
        });
    }

    /**
     * Build the prepared body tracking handler.
     */
    protected function buildPreparedBodyHandler(): Closure
    {
        return function ($handler) {
            return function ($request, #[SensitiveParameter] $options) use ($handler) {
                $options[self::PREPARED_BODY_OPTION] = $request->getBody();

                return $handler($request, $options);
            };
        };
    }

    /**
     * Build the before sending handler.
     */
    public function buildBeforeSendingHandler(): Closure
    {
        return function ($handler) {
            return function ($request, #[SensitiveParameter] $options) use ($handler) {
                ++$this->sendCount;

                $preparedBody = $options[self::PREPARED_BODY_OPTION] ?? $request->getBody();
                $request = $this->runBeforeSendingCallbacks($request, $options);

                // Direct stream mutation is a low-level escape hatch; only replacement
                // streams invalidate structured data.
                if ($request->getBody() !== $preparedBody) {
                    unset($options[self::DATA_OPTION]);
                }

                unset($options[self::PREPARED_BODY_OPTION]);

                return $handler($request, $options);
            };
        };
    }

    /**
     * Build the recorder handler.
     */
    public function buildRecorderHandler(): Closure
    {
        return function ($handler) {
            return function ($request, #[SensitiveParameter] $options) use ($handler) {
                $promise = $handler($request, $options);

                return $promise->then(
                    function ($response) use ($request, $options) {
                        $this->factory?->recordRequestResponsePair(
                            (new Request($request))
                                ->withData($options[self::DATA_OPTION] ?? [])
                                ->setRequestAttributes($this->attributes),
                            $this->newResponse($response)
                        );

                        return $response;
                    },
                    function ($reason) use ($request, $options) {
                        $this->factory?->recordRequestResponsePair(
                            (new Request($request))
                                ->withData($options[self::DATA_OPTION] ?? [])
                                ->setRequestAttributes($this->attributes),
                            $reason instanceof Throwable && ($response = $this->responseFromException($reason)) !== null
                                ? $this->newResponse($response)
                                : null,
                        );

                        return Create::rejectionFor($reason);
                    },
                );
            };
        };
    }

    /**
     * Build the stub handler.
     *
     * @throws StrayRequestException
     */
    public function buildStubHandler(): Closure
    {
        return function ($handler) {
            return function ($request, #[SensitiveParameter] $options) use ($handler) {
                $response = null;

                if ($this->stubCallbacks !== null && $this->stubCallbacks->isNotEmpty()) {
                    $stubRequest = (new Request($request))
                        ->withData($options[self::DATA_OPTION] ?? [])
                        ->setRequestAttributes($this->attributes);

                    // Call stubs directly: higher-order __invoke fails for array and string callables.
                    $response = $this->stubCallbacks
                        ->map(static fn (callable $callback) => $callback($stubRequest, $options))
                        ->filter()
                        ->first();
                }

                if (is_null($response)) {
                    if (! $this->isAllowedRequestUrl((string) $request->getUri())) {
                        throw new StrayRequestException((string) $request->getUri());
                    }

                    return $handler($request, $options);
                }

                $response = is_array($response) ? Factory::response($response) : $response;

                /** @var null|callable $onHeaders */
                $onHeaders = $options['on_headers'] ?? null;
                $sink = $options['sink'] ?? null;

                if ($onHeaders === null && $sink === null) {
                    return $response;
                }

                // Faked responses reach on_headers and the sink as transported ones do: headers first, then the body.
                return $response->then(function (ResponseInterface $psrResponse) use ($request, $onHeaders, $sink): ResponseInterface {
                    if (is_string($sink) && ! is_dir(dirname($sink))) {
                        $message = sprintf('Directory %s does not exist for sink value of %s', dirname($sink), $sink);

                        throw new RequestException($message, $request);
                    }

                    if ($onHeaders !== null) {
                        try {
                            $onHeaders($psrResponse, $request);
                        } catch (Throwable $e) {
                            throw new ResponseException('An error was encountered during the on_headers event', $request, $psrResponse, $e);
                        }
                    }

                    return $sink === null ? $psrResponse : $this->sinkStubHandler($sink)($psrResponse, $request);
                });
            };
        };
    }

    /**
     * Get the sink stub handler callback.
     *
     * A sink that stops accepting the body fails the request as a transport
     * would, with the response, so the callback also takes the request. A
     * subclass decorating the callback may still pass the response alone, as
     * Laravel's callback takes it; the request being sent is used then.
     *
     * @param resource|StreamInterface|string $sink
     * @return Closure(ResponseInterface, ?RequestInterface=): ResponseInterface
     */
    protected function sinkStubHandler(mixed $sink): Closure
    {
        $sentRequest = $this->request?->toPsrRequest();

        return function (ResponseInterface $psrResponse, ?RequestInterface $request = null) use ($sink, $sentRequest): ResponseInterface {
            /** @var RequestInterface $request */
            $request ??= $sentRequest;
            $body = $psrResponse->getBody()->getContents();
            $length = strlen($body);

            try {
                if (is_string($sink)) {
                    if (@file_put_contents($sink, $body) !== $length) {
                        throw new RuntimeException("Unable to write response body to sink [{$sink}].");
                    }

                    return $psrResponse;
                }
            } catch (Throwable $exception) {
                throw new ResponseException($exception->getMessage(), $request, $psrResponse, $exception);
            }

            for ($offset = 0; $offset < $length; $offset += self::STUB_SINK_CHUNK_SIZE) {
                $chunk = substr($body, $offset, self::STUB_SINK_CHUNK_SIZE);

                try {
                    $written = $sink instanceof StreamInterface ? $sink->write($chunk) : @fwrite($sink, $chunk);

                    if ($written === false) {
                        throw new RuntimeException('Unable to write to stream');
                    }
                } catch (Throwable $exception) {
                    throw new ResponseException($exception->getMessage(), $request, $psrResponse, $exception);
                }

                if ($written !== strlen($chunk)) {
                    throw new ResponseException('Unable to write to stream', $request, $psrResponse);
                }
            }

            if ($sink instanceof StreamInterface) {
                if ($sink->isSeekable()) {
                    $sink->rewind();
                }
            } elseif (stream_get_meta_data($sink)['seekable'] && ! @rewind($sink)) {
                throw new RuntimeException('Unable to rewind stream');
            }

            return $psrResponse;
        };
    }

    /**
     * Return idle database sessions before waiting for an external service.
     */
    protected function buildDatabaseReleaseHandler(): Closure
    {
        return (new ReleaseIdleDatabaseConnections)(...);
    }

    /**
     * Build the destination policy handler.
     */
    protected function buildDestinationPolicyHandler(): Closure
    {
        return function (callable $handler): Closure {
            return function (RequestInterface $request, #[SensitiveParameter] array $options) use ($handler): PromiseInterface {
                if (! isset($options[self::DESTINATION_POLICY_OPTION])) {
                    return $handler($request, $options);
                }

                return $this->sendToPolicyDestination(
                    $handler,
                    $options[self::DESTINATION_POLICY_OPTION],
                    $request,
                    $options,
                );
            };
        };
    }

    /**
     * Send one physical request to the addresses the destination policy vetted.
     *
     * @param array<string, mixed> $options
     *
     * @throws ConnectionException
     * @throws DestinationPolicyException
     * @throws DisallowedDestinationException
     */
    protected function sendToPolicyDestination(
        callable $handler,
        DestinationPolicy $policy,
        RequestInterface $request,
        #[SensitiveParameter]
        array $options,
    ): PromiseInterface {
        $proxy = $options['proxy'] ?? '';

        if (is_array($proxy)) {
            $proxy = $proxy[$request->getUri()->getScheme()] ?? '';
        }

        // The pins only bind the cURL handler, and raw cURL or proxy options could route around them.
        $unsupported = match (true) {
            ! empty($options['stream']) && ! CurlStreamingHandler::supports($options) => 'cannot stream responses with the fallback transport; use [sink] instead',
            $this->handler !== null => 'cannot use a custom handler',
            $proxy !== '' => 'cannot use a proxy configured for this scheme; select proxies in the destination policy',
            ! empty($options['curl']) => 'cannot set raw [curl] options',
            default => null,
        };

        if ($unsupported !== null) {
            throw new DisallowedDestinationException("Destination-restricted requests {$unsupported}.");
        }

        CurlCapabilities::ensurePinningSupported();

        try {
            [$destination, $limits] = $this->resolveDestinationWithinTimeout(
                $policy,
                (string) $request->getUri(),
                $options,
            );
            $options = array_replace($options, $limits);
        } catch (ConnectionException $exception) {
            $this->dispatchConnectionFailedEvent(
                (new Request($request))->setRequestAttributes($this->attributes),
                $exception,
            );

            throw $exception;
        }

        if ($destination->usesHttpsProxy()) {
            CurlCapabilities::ensureHttpsProxySupported($destination->resolvedHost, $destination->resolvedPort);
        }

        $options['curl'] = $destination->curlOptions();
        $options['proxy'] = $destination->proxy ?? '';

        // cURL applies the pins only to an exactly matching host ("example.com." resolves
        // through DNS instead), so send the URL in the normalized form the policy vetted.
        $request = $request->withUri($destination->uri, true);

        if ($destination->proxy === null) {
            return $handler($request, $options);
        }

        // A reused connection to a proxy hostname can bypass the address this policy
        // just vetted, so keep its real-hostname DNS pins and connections
        // request-owned. Every connection to a literal proxy reaches its vetted address.
        if ($options['curl'] !== []) {
            $handler = $this->newIsolatedHandler();
        }

        // Connection exceptions carry no cURL error number, so read it from the transfer statistics.
        $errorNumber = null;
        $onStats = $options['on_stats'] ?? null;

        $options['on_stats'] = static function (TransferStats $stats) use ($onStats, &$errorNumber): void {
            $errorNumber = $stats->getHandlerErrorData();

            if ($onStats !== null) {
                $onStats($stats);
            }
        };

        return $handler($request, $options)->otherwise(function (mixed $reason) use ($request, &$errorNumber): PromiseInterface {
            if ($reason instanceof ConnectException
                && in_array($errorNumber, [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_CONNECT], true)) {
                $reason = new ProxyConnectionException($reason->getMessage(), 0, $reason);

                $this->dispatchConnectionFailedEvent(
                    (new Request($request))->setRequestAttributes($this->attributes),
                    $reason,
                );
            }

            return Create::rejectionFor($reason);
        });
    }

    /**
     * Resolve a destination and deduct DNS time from the positive request limits.
     *
     * @param array<string, mixed> $options
     * @return array{ResolvedDestination, array<string, float>}
     */
    private function resolveDestinationWithinTimeout(DestinationPolicy $policy, string $url, #[SensitiveParameter] array $options): array
    {
        // Guzzle treats a zero limit as unlimited, so only positive limits bound resolution.
        $limits = [];

        foreach (['connect_timeout', 'timeout'] as $option) {
            if (is_numeric($options[$option] ?? null) && $options[$option] > 0) {
                $limits[$option] = (float) $options[$option];
            }
        }

        $startedAt = hrtime(true);
        $destination = $policy->resolve(
            $url,
            $limits === [] ? self::DEFAULT_DESTINATION_RESOLUTION_TIMEOUT : min($limits),
        );
        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;

        foreach ($limits as $option => $seconds) {
            $limits[$option] = $seconds - $elapsed;

            // cURL counts limits in whole milliseconds, and zero would remove the limit.
            if ($limits[$option] < 0.001) {
                throw new DestinationResolutionException(
                    'The request timeout ran out while resolving the destination.',
                );
            }
        }

        return [$destination, $limits];
    }

    /**
     * Execute the "before sending" callbacks.
     *
     * @param array<string, mixed> $options
     */
    public function runBeforeSendingCallbacks(RequestInterface $request, #[SensitiveParameter] array $options): RequestInterface
    {
        return tap($request, function (&$request) use ($options) {
            $preparedBody = $options[self::PREPARED_BODY_OPTION] ?? $request->getBody();
            unset($options[self::PREPARED_BODY_OPTION]);

            $originalData = $options[self::DATA_OPTION] ?? [];
            $data = $request->getBody() === $preparedBody ? $originalData : [];

            $this->beforeSendingCallbacks->each(function ($callback) use (
                &$data,
                &$request,
                $options,
                $originalData,
                $preparedBody
            ) {
                $callbackResult = call_user_func(
                    $callback,
                    (new Request($request))
                        ->withData($data)
                        ->setRequestAttributes($this->attributes),
                    $options,
                    $this
                );

                if ($callbackResult instanceof RequestInterface) {
                    $request = $callbackResult;
                } elseif ($callbackResult instanceof Request) {
                    $request = $callbackResult->toPsrRequest();
                }

                $data = $request->getBody() === $preparedBody ? $originalData : [];
            });

            // RequestSending observes the initial request; response callbacks and
            // retry policies need any replacement returned by later callbacks.
            if ($this->request?->toPsrRequest() !== $request) {
                $this->request = (new Request($request))
                    ->withData($data)
                    ->setRequestAttributes($this->attributes);
            }
        });
    }

    /**
     * Replace the given options with the current request options.
     *
     * @param array<string, mixed> ...$options
     * @return array<string, mixed>
     */
    public function mergeOptions(#[SensitiveParameter] array ...$options): array
    {
        foreach ($options as $layer) {
            $this->validateRequestOptions($layer, 'request options');
        }

        $merged = $this->mergeOptionLayers(
            $this->baseOptions,
            $this->connectionOptions(),
            $this->options,
            ...$options,
        );

        $merged['cookies'] = $this->cookies;

        return $merged;
    }

    /**
     * Create a new response instance using the given PSR response.
     */
    protected function newResponse(ResponseInterface $response): Response
    {
        return tap(new Response($response), function (Response $response) {
            if ($this->truncateExceptionsAt === null) {
                return;
            }

            $this->truncateExceptionsAt === false
                ? $response->dontTruncateExceptions()
                : $response->truncateExceptionsAt($this->truncateExceptionsAt);
        });
    }

    /**
     * Execute the "after response" callbacks.
     */
    protected function runAfterResponseCallbacks(Response $response): Response
    {
        foreach ($this->afterResponseCallbacks as $callback) {
            $returnedResponse = $callback($response, $this->request);

            if ($returnedResponse instanceof Response) {
                $response = $returnedResponse;
            }
        }

        return $response;
    }

    /**
     * Register a stub callable that will intercept requests and be able to return stub responses.
     *
     * @param callable|Collection<array-key, callable> $callback
     * @return $this
     */
    public function stub(callable|Collection $callback): static
    {
        $this->stubCallbacks = $callback instanceof Collection
            ? $callback
            : new Collection([$callback]);

        return $this;
    }

    /**
     * Indicate that an exception should be thrown if any request is not faked.
     *
     * @return $this
     */
    public function preventStrayRequests(bool $prevent = true): static
    {
        $this->preventStrayRequests = $prevent;

        return $this;
    }

    /**
     * Allow stray, unfaked requests for specific URL patterns.
     *
     * @param array<int, string> $only
     * @return $this
     */
    public function allowStrayRequests(array $only): static
    {
        $this->allowedStrayRequestUrls = array_values($only);

        return $this;
    }

    /**
     * Determine if the given URL is allowed as a stray request.
     */
    public function isAllowedRequestUrl(string $url): bool
    {
        if (! $this->preventStrayRequests) {
            return true;
        }

        // Keep this loop to avoid an extra callback per pattern.
        foreach ($this->allowedStrayRequestUrls as $pattern) {
            if (Str::is($pattern, $url)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Toggle asynchronicity in requests.
     *
     * @template T of bool = true
     *
     * @param T $async
     * @return static<T>
     *
     * @phpstan-self-out static<T>
     */
    public function async(bool $async = true): static
    {
        // @phpstan-ignore assign.propertyType (the receiver's new state takes effect after the call)
        $this->async = $async;

        // @phpstan-ignore return.type (The fluent setter returns the same receiver with its new generic state.)
        return $this;
    }

    /**
     * Retrieve the pending request promise.
     */
    public function getPromise(): ?PromiseInterface
    {
        return $this->promise;
    }

    /**
     * Dispatch the RequestSending event if a dispatcher is available.
     */
    protected function dispatchRequestSendingEvent(): void
    {
        if (($dispatcher = $this->factory?->getDispatcher()) && $dispatcher->hasListeners(RequestSending::class)) {
            $dispatcher->dispatch(new RequestSending($this->request));
        }
    }

    /**
     * Dispatch the ResponseReceived event if a dispatcher is available.
     */
    protected function dispatchResponseReceivedEvent(Response $response): void
    {
        if (! ($dispatcher = $this->factory?->getDispatcher()) || ! $this->request || ! $dispatcher->hasListeners(ResponseReceived::class)) {
            return;
        }

        $dispatcher->dispatch(new ResponseReceived($this->request, $response));
    }

    /**
     * Dispatch the ConnectionFailed event if a dispatcher is available.
     */
    protected function dispatchConnectionFailedEvent(Request $request, ConnectionException $exception): void
    {
        if (($dispatcher = $this->factory?->getDispatcher()) && $dispatcher->hasListeners(ConnectionFailed::class)) {
            $dispatcher->dispatch(new ConnectionFailed($request, $exception));
        }
    }

    /**
     * Indicate that request exceptions should be truncated to the given length.
     *
     * @return $this
     */
    public function truncateExceptionsAt(int $length): static
    {
        $this->truncateExceptionsAt = $length;

        return $this;
    }

    /**
     * Indicate that request exceptions should not be truncated.
     *
     * @return $this
     */
    public function dontTruncateExceptions(): static
    {
        $this->truncateExceptionsAt = false;

        return $this;
    }

    /**
     * Get the response to use for HTTP error handling, if any.
     */
    protected function responseFromException(Throwable $e): ?ResponseInterface
    {
        // Guzzle can attach a response as soon as headers arrive, even if the body transfer fails.
        return $e instanceof ResponseException && ! $e instanceof ResponseTransferException
            ? $e->getResponse()
            : null;
    }

    /**
     * Handle the given transport exception.
     *
     * @throws ConnectionException
     */
    protected function marshalTransportException(TransferException $e): void
    {
        $exception = new ConnectionException($e->getMessage(), 0, $e);

        $request = (new Request($e->getRequest()))->setRequestAttributes($this->attributes);

        $this->dispatchConnectionFailedEvent($request, $exception);

        throw $exception;
    }

    /**
     * Handle the given transport exception that carried a response.
     *
     * @throws ConnectionException
     * @throws HttpRequestException
     */
    protected function marshalTransportExceptionWithResponse(TransferException $e, ResponseInterface $response): void
    {
        $response = $this->populateResponse($this->newResponse($response));

        throw $response->toException() ?? new ConnectionException($e->getMessage(), 0, $e);
    }

    /**
     * Preserve an asynchronous transfer failure even when its response status is successful.
     */
    protected function marshalAsyncTransportExceptionWithResponse(Throwable $e, ResponseInterface $response): Response|ConnectionException
    {
        $response = $this->populateResponse($this->newResponse($response));

        return $response->failed() ? $response : new ConnectionException($e->getMessage(), 0, $e);
    }

    /**
     * Set the client instance.
     *
     * The client owns its whole handler stack, so destination policies do not apply to it.
     *
     * @return $this
     */
    public function setClient(ClientInterface $client): static
    {
        if ($this->transport !== null) {
            throw new InvalidArgumentException('A custom client cannot be combined with transport().');
        }

        $this->client = $client;

        return $this;
    }

    /**
     * Create a new client instance using the given handler.
     *
     * Destination-restricted requests reject custom handlers, since their pins only bind the cURL handler.
     *
     * @return $this
     */
    public function setHandler(callable $handler): static
    {
        if ($this->transport !== null) {
            throw new InvalidArgumentException('A custom handler cannot be combined with transport().');
        }

        $this->handler = $handler;

        return $this;
    }

    /**
     * Get the pending request options.
     *
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->mergeOptionLayers(
            $this->baseOptions,
            $this->connectionOptions(),
            $this->options,
        );
    }

    /**
     * Override the connection's transport for this request.
     *
     * @return $this
     */
    public function transport(HttpTransport $transport): static
    {
        if ($this->client !== null || $this->handler !== null) {
            throw new InvalidArgumentException('The transport cannot be combined with a custom client or handler.');
        }

        $this->transport = $transport;

        return $this;
    }

    /**
     * Determine if the request selects the built-in Swoole transport.
     *
     * @internal
     */
    public function usesSwooleTransport(): bool
    {
        if ($this->client !== null || $this->handler !== null) {
            return false;
        }

        $transport = $this->transport ?? ($this->connection === null ? null : $this->factory?->getConnectionTransport($this->connection));

        return $transport === HttpTransport::Swoole;
    }

    /**
     * Set the pending request connection.
     *
     * @param null|array<string, mixed> $config
     * @return $this
     */
    public function connection(string $connection, #[SensitiveParameter] ?array $config = null): static
    {
        if ($this->factory !== null && ! $this->factory->hasConnection($connection)) {
            throw new InvalidArgumentException("Connection [{$connection}] is not registered.");
        }

        if ($config !== null) {
            $this->validateRequestOptions($config, 'per-call HTTP connection options');
        }

        $this->connection = $connection;
        $this->connectionConfig = $config;

        return $this;
    }

    /**
     * Get the pending request connection.
     */
    public function getConnection(): ?string
    {
        return $this->connection;
    }

    /**
     * Get the pending request connection configuration.
     *
     * @return null|array<string, mixed>
     */
    public function getConnectionConfig(): ?array
    {
        return $this->connectionConfig;
    }

    /**
     * Get the effective request-option preset for the selected connection.
     *
     * @return array<string, mixed>
     */
    protected function connectionOptions(): array
    {
        if ($this->client !== null || $this->connection === null) {
            return [];
        }

        if ($this->connectionConfig !== null) {
            return $this->connectionConfig;
        }

        return $this->factory?->getConnectionOptions($this->connection) ?? [];
    }

    /**
     * Reject options whose ownership belongs to dedicated APIs.
     *
     * @param array<string, mixed> $options
     */
    protected function validateRequestOptions(#[SensitiveParameter] array $options, string $source): void
    {
        ReservedOptions::reject($options, false, $source);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
