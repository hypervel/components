<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use BackedEnum;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Coroutine\Waiter;
use Hypervel\Database\DatabaseTransactionState;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Foundation\Testing\RequestContextSynchronizer;
use Hypervel\Foundation\Testing\Stubs\FakeMiddleware;
use Hypervel\Http\Request;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\HttpServer\Events\ResponseSent;
use Hypervel\Session\Store as SessionStore;
use Hypervel\Support\Collection;
use Hypervel\Testing\LoggedExceptionCollection;
use Hypervel\Testing\TestResponse;
use SensitiveParameter;
use Stringable;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function array_merge;
use function array_push;
use function array_replace;
use function base64_encode;
use function is_array;
use function is_null;
use function json_encode;
use function mb_strlen;
use function method_exists;
use function spl_object_id;
use function str_starts_with;
use function strtoupper;
use function strtr;
use function substr;
use function trim;

trait MakesHttpRequests
{
    /**
     * Additional headers for the request.
     *
     * @var array<string, mixed>
     */
    protected array $defaultHeaders = [];

    /**
     * Additional cookies for the request.
     *
     * @var array<string, mixed>
     */
    protected array $defaultCookies = [];

    /**
     * Additional cookies that will not be encrypted for the request.
     *
     * @var array<string, mixed>
     */
    protected array $unencryptedCookies = [];

    /**
     * Additional server variables for the request.
     *
     * @var array<string, mixed>
     */
    protected array $serverVariables = [];

    /**
     * Indicates whether redirects should be followed.
     */
    protected bool $followRedirects = false;

    /**
     * Indicates whether cookies should be encrypted.
     */
    protected bool $encryptCookies = true;

    /**
     * Indicated whether JSON requests should be performed "with credentials" (cookies).
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/API/XMLHttpRequest/withCredentials
     */
    protected bool $withCredentials = false;

    /**
     * The coroutine waiter for test requests.
     */
    protected static ?Waiter $waiter = null;

    /**
     * Define additional headers to be sent with the request.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function withHeaders(array $headers): static
    {
        $this->defaultHeaders = array_merge($this->defaultHeaders, $headers);

        return $this;
    }

    /**
     * Add a header to be sent with the request.
     *
     * @return $this
     */
    public function withHeader(string $name, string $value): static
    {
        $this->defaultHeaders[$name] = $value;

        return $this;
    }

    /**
     * Remove a header from the request.
     *
     * @return $this
     */
    public function withoutHeader(string $name): static
    {
        unset($this->defaultHeaders[$name]);

        return $this;
    }

    /**
     * Remove headers from the request.
     *
     * @param array<int, string> $headers
     * @return $this
     */
    public function withoutHeaders(array $headers): static
    {
        foreach ($headers as $name) {
            $this->withoutHeader($name);
        }

        return $this;
    }

    /**
     * Add an authorization token for the request.
     *
     * @return $this
     */
    public function withToken(#[SensitiveParameter] string $token, string $type = 'Bearer'): static
    {
        return $this->withHeader('Authorization', $type . ' ' . $token);
    }

    /**
     * Add a basic authentication header to the request with the given credentials.
     *
     * @return $this
     */
    public function withBasicAuth(string $username, #[SensitiveParameter] string $password): static
    {
        return $this->withToken(base64_encode("{$username}:{$password}"), 'Basic');
    }

    /**
     * Remove the authorization token from the request.
     *
     * @return $this
     */
    public function withoutToken(): static
    {
        return $this->withoutHeader('Authorization');
    }

    /**
     * Flush all the configured headers.
     *
     * @return $this
     */
    public function flushHeaders(): static
    {
        $this->defaultHeaders = [];

        return $this;
    }

    /**
     * Define a set of server variables to be sent with the requests.
     *
     * @param array<string, mixed> $server
     * @return $this
     */
    public function withServerVariables(array $server): static
    {
        $this->serverVariables = $server;

        return $this;
    }

    /**
     * Disable middleware for the test.
     *
     * @param null|array<int, string>|string $middleware
     * @return $this
     */
    public function withoutMiddleware($middleware = null): static
    {
        if (is_null($middleware)) {
            $this->app->instance('middleware.disable', true);

            return $this;
        }

        foreach ((array) $middleware as $abstract) {
            $this->app->instance($abstract, new FakeMiddleware);
        }

        return $this;
    }

    /**
     * Enable the given middleware for the test.
     *
     * @param null|array<int, string>|string $middleware
     * @return $this
     */
    public function withMiddleware($middleware = null): static
    {
        if (is_null($middleware)) {
            $this->app->forgetInstance('middleware.disable');

            return $this;
        }

        foreach ((array) $middleware as $abstract) {
            $this->app->forgetInstance($abstract);
        }

        return $this;
    }

    /**
     * Define additional cookies to be sent with the request.
     *
     * @param array<string, mixed> $cookies
     * @return $this
     */
    public function withCookies(array $cookies): static
    {
        $this->defaultCookies = array_merge($this->defaultCookies, $cookies);

        return $this;
    }

    /**
     * Add a cookie to be sent with the request.
     *
     * @return $this
     */
    public function withCookie(string $name, string $value): static
    {
        $this->defaultCookies[$name] = $value;

        return $this;
    }

    /**
     * Define additional cookies that will not be encrypted before sending with the request.
     *
     * @param array<string, mixed> $cookies
     * @return $this
     */
    public function withUnencryptedCookies(array $cookies): static
    {
        $this->unencryptedCookies = array_merge($this->unencryptedCookies, $cookies);

        return $this;
    }

    /**
     * Add a cookie that will not be encrypted before sending with the request.
     *
     * @return $this
     */
    public function withUnencryptedCookie(string $name, string $value): static
    {
        $this->unencryptedCookies[$name] = $value;

        return $this;
    }

    /**
     * Automatically follow any redirects returned from the response.
     *
     * @return $this
     */
    public function followingRedirects(): static
    {
        $this->followRedirects = true;

        return $this;
    }

    /**
     * Include cookies and authorization headers for JSON requests.
     *
     * @return $this
     */
    public function withCredentials(): static
    {
        $this->withCredentials = true;

        return $this;
    }

    /**
     * Disable automatic encryption of cookie values.
     *
     * @return $this
     */
    public function disableCookieEncryption(): static
    {
        $this->encryptCookies = false;

        return $this;
    }

    /**
     * Set the referer header and previous URL session value in order to simulate a previous request.
     *
     * @return $this
     */
    public function from(string $url): static
    {
        $this->app->make('session')->setPreviousUrl($url);

        return $this->withHeader('referer', $url);
    }

    /**
     * Set the referer header and previous URL session value from a given route in order to simulate a previous request.
     *
     * @return $this
     */
    public function fromRoute(BackedEnum|string $name, mixed $parameters = []): static
    {
        return $this->from($this->app->make('url')->route($name, $parameters));
    }

    /**
     * Set the Precognition header to "true".
     *
     * @return $this
     */
    public function withPrecognition(): static
    {
        return $this->withHeader('Precognition', 'true');
    }

    /**
     * Visit the given URI with a GET request.
     *
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function get(Stringable|string $uri, array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('GET', $uri, [], $cookies, [], $server);
    }

    /**
     * Visit the given URI with a GET request, expecting a JSON response.
     *
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function getJson(Stringable|string $uri, array $headers = [], int $options = 0): TestResponse
    {
        return $this->json('GET', $uri, [], $headers, $options);
    }

    /**
     * Visit the given URI with a POST request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function post(Stringable|string $uri, array $data = [], array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('POST', $uri, $data, $cookies, [], $server);
    }

    /**
     * Visit the given URI with a POST request, expecting a JSON response.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function postJson(Stringable|string $uri, array $data = [], array $headers = [], int $options = 0): TestResponse
    {
        return $this->json('POST', $uri, $data, $headers, $options);
    }

    /**
     * Visit the given URI with a PUT request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function put(Stringable|string $uri, array $data = [], array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('PUT', $uri, $data, $cookies, [], $server);
    }

    /**
     * Visit the given URI with a PUT request, expecting a JSON response.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function putJson(Stringable|string $uri, array $data = [], array $headers = [], int $options = 0): TestResponse
    {
        return $this->json('PUT', $uri, $data, $headers, $options);
    }

    /**
     * Visit the given URI with a PATCH request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function patch(Stringable|string $uri, array $data = [], array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('PATCH', $uri, $data, $cookies, [], $server);
    }

    /**
     * Visit the given URI with a PATCH request, expecting a JSON response.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function patchJson(Stringable|string $uri, array $data = [], array $headers = [], int $options = 0): TestResponse
    {
        return $this->json('PATCH', $uri, $data, $headers, $options);
    }

    /**
     * Visit the given URI with a DELETE request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function delete(Stringable|string $uri, array $data = [], array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('DELETE', $uri, $data, $cookies, [], $server);
    }

    /**
     * Visit the given URI with a DELETE request, expecting a JSON response.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function deleteJson(Stringable|string $uri, array $data = [], array $headers = [], int $options = 0): TestResponse
    {
        return $this->json('DELETE', $uri, $data, $headers, $options);
    }

    /**
     * Visit the given URI with an OPTIONS request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function options(Stringable|string $uri, array $data = [], array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('OPTIONS', $uri, $data, $cookies, [], $server);
    }

    /**
     * Visit the given URI with an OPTIONS request, expecting a JSON response.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function optionsJson(Stringable|string $uri, array $data = [], array $headers = [], int $options = 0): TestResponse
    {
        return $this->json('OPTIONS', $uri, $data, $headers, $options);
    }

    /**
     * Visit the given URI with a HEAD request.
     *
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function head(Stringable|string $uri, array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('HEAD', $uri, [], $cookies, [], $server);
    }

    /**
     * Visit the given URI with a QUERY request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function query(Stringable|string $uri, array $data = [], array $headers = []): TestResponse
    {
        $server = $this->transformHeadersToServerVars($headers);
        $cookies = $this->prepareCookiesForRequest();

        return $this->call('QUERY', $uri, $data, $cookies, [], $server);
    }

    /**
     * Visit the given URI with a QUERY request, expecting a JSON response.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function queryJson(
        Stringable|string $uri,
        array $data = [],
        array $headers = [],
        int $options = 0,
    ): TestResponse {
        return $this->json('QUERY', $uri, $data, $headers, $options);
    }

    /**
     * Call the given URI with a JSON request.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     * @return TestResponse<SymfonyResponse>
     */
    public function json(string $method, Stringable|string $uri, array $data = [], array $headers = [], int $options = 0): TestResponse
    {
        $files = $this->extractFilesFromDataArray($data);

        $content = json_encode($data, $options);

        $headers = array_merge([
            'CONTENT_LENGTH' => mb_strlen($content, '8bit'),
            'CONTENT_TYPE' => 'application/json',
            'Accept' => 'application/json',
        ], $headers);

        return $this->call(
            $method,
            $uri,
            [],
            $this->prepareCookiesForJsonRequest(),
            $files,
            $this->transformHeadersToServerVars($headers),
            $content
        );
    }

    /**
     * Call the given URI and return the Response.
     *
     * Each test request runs in a fresh coroutine via the Waiter to ensure
     * coroutine-local Context isolation. RequestContext is seeded because
     * tests bypass the HttpServer\Server adapter which normally does this
     * in onRequest().
     *
     * @param array<array-key, mixed> $parameters
     * @param array<string, mixed> $cookies
     * @param array<array-key, mixed> $files
     * @param array<string, mixed> $server
     * @return TestResponse<SymfonyResponse>
     */
    public function call(
        string $method,
        Stringable|string $uri,
        array $parameters = [],
        array $cookies = [],
        array $files = [],
        array $server = [],
        ?string $content = null
    ): TestResponse {
        $parentTransactions = DatabaseTransactionState::current();

        $response = $this->getWaiter()->wait(function () use ($method, $uri, $parameters, $cookies, $files, $server, $content, $parentTransactions): TestResponse {
            $transactions = DatabaseTransactionState::current();
            $resolver = $this->app->make('db.resolver');
            $synchronizer = new RequestContextSynchronizer;

            if ($resolver instanceof DatabaseConnectionResolver) {
                $synchronizer->syncTransactionState($parentTransactions, $transactions, $resolver->getRetainedConnections());
            }

            try {
                $kernel = $this->app->make(HttpKernel::class);

                $files = array_merge($files, $this->extractFilesFromDataArray($parameters));

                $symfonyRequest = SymfonyRequest::create(
                    $this->prepareUrlForRequest($uri),
                    $method,
                    $parameters,
                    $cookies,
                    $files,
                    array_replace($this->serverVariables, $server),
                    $content
                );

                $request = $this->createTestRequest($symfonyRequest);

                // Seed coroutine Context — tests bypass the HttpServer\Server adapter
                // which normally does this in onRequest().
                RequestContext::set($request);

                $this->dispatchRequestLifecycleEvent(
                    RequestReceived::class,
                    $request
                );

                $response = $kernel->handle($request);

                $this->dispatchRequestLifecycleEvent(
                    RequestHandled::class,
                    $request,
                    $response
                );

                $this->dispatchRequestLifecycleEvent(
                    ResponseSent::class,
                    $request,
                    $response
                );

                $kernel->terminate($request, $response);

                // Snapshot route parameters onto the request before the coroutine
                // ends. Route parameters are stored in coroutine Context which is
                // destroyed when this waiter coroutine finishes. The snapshot
                // allows test assertions like $response->baseRequest->route('param')
                // to access parameters after the coroutine is gone.
                $route = $request->route();
                if ($route && $route->hasParameters()) {
                    $request->attributes->set('_route_params', $route->parameters());
                }

                RequestContext::set($request, \Hypervel\Coroutine\Coroutine::parentId());

                $this->syncRequestContextToParent($request);

                return $this->createTestResponse($response, $request);
            } finally {
                if ($resolver instanceof DatabaseConnectionResolver) {
                    // Lazy refresh may have retained a connection during this request.
                    $synchronizer->syncTransactionState($transactions, $parentTransactions, $resolver->getRetainedConnections());
                }
            }
        }, 10.0, copyContext: true);

        // Follow redirects from the test coroutine, so each followed request syncs its
        // session, authentication and request state back to the test.
        if ($this->followRedirects) {
            return $this->followRedirects($response);
        }

        return $response;
    }

    /**
     * Turn the given URI into a fully-qualified URL.
     */
    protected function prepareUrlForRequest(Stringable|string $uri): string
    {
        $uri = (string) $uri;

        if (str_starts_with($uri, '/')) {
            $uri = substr($uri, 1);
        }

        return trim(url($uri), '/');
    }

    /**
     * Sync durable request Context state to the test coroutine.
     */
    protected function syncRequestContextToParent(Request $request): void
    {
        $synchronizer = new RequestContextSynchronizer;

        // A read-only session is never saved, so the test keeps the session it had before
        // the request, just as the next real request would load the unchanged stored session.
        if (! $request->hasSession() || ! $request->session()->isReadOnly()) {
            $synchronizer->syncSnapshotToParent(
                $this->sessionContextSnapshot($request),
                $this->sessionContextKeys()
            );
        }

        $synchronizer->syncContextKeysToParent($this->authenticationContextKeys());
    }

    /**
     * Get a snapshot of durable session Context state for the completed request.
     *
     * @return array<string, mixed>
     */
    protected function sessionContextSnapshot(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        /** @var SessionStore $session */
        $session = $request->session();
        [$startedKey, $idKey, $attributesKey] = $this->sessionStoreContextKeys($session);

        return [
            SessionStore::CONTEXT_KEY => $session,
            $startedKey => $session->isStarted(),
            $idKey => $session->getId(),
            $attributesKey => $session->all(),
        ];
    }

    /**
     * Get durable session Context keys.
     *
     * @return array<int, string>
     */
    protected function sessionContextKeys(): array
    {
        $keys = [SessionStore::CONTEXT_KEY];

        // Read the copied child Context before synchronizing a request without a session.
        $session = CoroutineContext::get(SessionStore::CONTEXT_KEY);

        if ($session instanceof SessionStore) {
            array_push($keys, ...$this->sessionStoreContextKeys($session));
        }

        return $keys;
    }

    /**
     * Get the Context keys for the given session store.
     *
     * @return array<int, string>
     */
    protected function sessionStoreContextKeys(SessionStore $session): array
    {
        $suffix = (string) spl_object_id($session);

        return [
            SessionStore::STARTED_CONTEXT_KEY_PREFIX . $suffix,
            SessionStore::ID_CONTEXT_KEY_PREFIX . $suffix,
            SessionStore::ATTRIBUTES_CONTEXT_KEY_PREFIX . $suffix,
        ];
    }

    /**
     * Get durable authentication Context keys.
     *
     * @return array<int, string>
     */
    protected function authenticationContextKeys(): array
    {
        if (! $this->app->bound('auth')) {
            return [];
        }

        $auth = $this->app->make('auth');

        if (! method_exists($auth, 'getAuthContextKeys')) {
            return [];
        }

        return $auth->getAuthContextKeys();
    }

    /**
     * Transform headers array to array of $_SERVER vars with HTTP_* format.
     *
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    protected function transformHeadersToServerVars(array $headers): array
    {
        return (new Collection(array_merge($this->defaultHeaders, $headers)))->mapWithKeys(function ($value, $name) {
            $name = strtr(strtoupper($name), '-', '_');

            return [$this->formatServerHeaderKey($name) => $value];
        })->all();
    }

    /**
     * Format the header name for the server array.
     */
    protected function formatServerHeaderKey(string $name): string
    {
        if (! str_starts_with($name, 'HTTP_') && $name !== 'CONTENT_TYPE' && $name !== 'REMOTE_ADDR') {
            return 'HTTP_' . $name;
        }

        return $name;
    }

    /**
     * Extract the file uploads from the given data array.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    protected function extractFilesFromDataArray(array &$data): array
    {
        $files = [];

        foreach ($data as $key => $value) {
            if ($value instanceof SymfonyUploadedFile) {
                $files[$key] = $value;

                unset($data[$key]);
            }

            if (is_array($value)) {
                $files[$key] = $this->extractFilesFromDataArray($value);

                $data[$key] = $value;
            }
        }

        return $files;
    }

    /**
     * If enabled, encrypt cookie values for request.
     *
     * @return array<string, mixed>
     */
    protected function prepareCookiesForRequest(): array
    {
        if (! $this->encryptCookies) {
            return array_merge($this->defaultCookies, $this->unencryptedCookies);
        }

        return (new Collection($this->defaultCookies))
            ->map(fn ($value, $key) => encrypt(CookieValuePrefix::create($key, app('encrypter')->getKey()) . $value, false))
            ->merge($this->unencryptedCookies)
            ->all();
    }

    /**
     * Prepare cookies for JSON requests.
     *
     * @return array<string, mixed>
     */
    protected function prepareCookiesForJsonRequest(): array
    {
        return $this->withCredentials ? $this->prepareCookiesForRequest() : [];
    }

    /**
     * Follow a redirect chain until a non-redirect is received.
     *
     * @param TestResponse<SymfonyResponse> $response
     * @return TestResponse<SymfonyResponse>
     */
    protected function followRedirects($response): TestResponse
    {
        $this->followRedirects = false;

        while ($response->isRedirect()) {
            $response = $this->get($response->headers->get('Location'));
        }

        return $response;
    }

    /**
     * Create the request instance used for testing from the given Symfony request.
     */
    protected function createTestRequest(SymfonyRequest $symfonyRequest): Request
    {
        return Request::createFromBase($symfonyRequest);
    }

    /**
     * Create the test response instance from the given response.
     *
     * @template TResponse of SymfonyResponse
     *
     * @param TResponse $response
     * @return TestResponse<TResponse>
     */
    protected function createTestResponse(SymfonyResponse $response, ?Request $request = null): TestResponse
    {
        return tap(TestResponse::fromBaseResponse($response, $request), function ($response) {
            $response->withExceptions(
                $this->app->bound(LoggedExceptionCollection::class)
                    ? $this->app->make(LoggedExceptionCollection::class)
                    : new LoggedExceptionCollection
            );
        });
    }

    /**
     * Dispatch a request lifecycle event if enabled.
     *
     * Tests bypass the HttpServer\Server adapter, so lifecycle events must be
     * dispatched here for Telescope and other watchers to work in test contexts.
     */
    protected function dispatchRequestLifecycleEvent(
        string $eventClass,
        Request $request,
        ?SymfonyResponse $response = null
    ): void {
        if (! $this->app->bound('events')) {
            return;
        }

        $eventDispatcher = $this->app->make('events');

        if (! $eventDispatcher->hasListeners($eventClass)) {
            return;
        }

        $eventDispatcher->dispatch(new $eventClass(
            request: $request,
            response: $response,
            server: 'http'
        ));
    }

    /**
     * Get the coroutine waiter for test requests.
     */
    protected function getWaiter(): Waiter
    {
        return static::$waiter ??= new Waiter;
    }
}
