<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Concerns;

use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Routing\Registrar;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Hypervel\Foundation\Testing\Concerns\MakesHttpRequests;
use Hypervel\Foundation\Testing\Stubs\FakeMiddleware;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\HttpServer\Events\ResponseSent;
use Hypervel\Routing\Router;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\LoggedExceptionCollection;
use Hypervel\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionMethod;
use SensitiveParameter;

use function base64_encode;
use function call_user_func;
use function json_decode;
use function spl_object_id;
use function strlen;

class MakesHttpRequestsTest extends TestCase
{
    protected array $defaultHeaders = ['X-Header' => 'declared'];

    public function testFromSetsHeaderAndSession(): void
    {
        $this->from('previous/url');

        $this->assertSame('previous/url', $this->defaultHeaders['HTTP_REFERER']);
        $this->assertSame('previous/url', $this->app->make('session')->previousUrl());
    }

    public function testFromRouteSetsHeaderAndSession(): void
    {
        $router = $this->app->make(Registrar::class);

        $router->get('previous/url', fn () => 'ok')->name('previous-url');

        $this->fromRoute('previous-url');

        $this->assertSame('http://localhost/previous/url', $this->defaultHeaders['HTTP_REFERER']);
        $this->assertSame('http://localhost/previous/url', $this->app->make('session')->previousUrl());
    }

    public function testFromRemoveHeader(): void
    {
        $this->withHeader('name', 'Milwad')->from('previous/url');

        $this->assertSame('Milwad', $this->defaultHeaders['HTTP_NAME']);

        $this->withoutHeader('Name')->from('previous/url');

        $this->assertArrayNotHasKey('HTTP_NAME', $this->defaultHeaders);
    }

    public function testFromRemoveHeaders(): void
    {
        $this->withHeaders([
            'name' => 'Milwad',
            'foo' => 'bar',
        ])->from('previous/url');

        $this->assertSame('Milwad', $this->defaultHeaders['HTTP_NAME']);
        $this->assertSame('bar', $this->defaultHeaders['HTTP_FOO']);

        $this->withoutHeaders(['name', 'foo'])->from('previous/url');

        $this->assertArrayNotHasKey('HTTP_NAME', $this->defaultHeaders);
        $this->assertArrayNotHasKey('HTTP_FOO', $this->defaultHeaders);
    }

    public function testWithTokenSetsAuthorizationHeader(): void
    {
        $this->withToken('foobar');
        $this->assertSame('Bearer foobar', $this->defaultHeaders['HTTP_AUTHORIZATION']);

        $this->withToken('foobar', 'Basic');
        $this->assertSame('Basic foobar', $this->defaultHeaders['HTTP_AUTHORIZATION']);
    }

    public function testWithBasicAuthSetsAuthorizationHeader(): void
    {
        $callback = function ($username, $password) {
            return base64_encode("{$username}:{$password}");
        };

        $username = 'foo';
        $password = 'bar';

        $this->withBasicAuth($username, $password);
        $this->assertSame('Basic ' . $callback($username, $password), $this->defaultHeaders['HTTP_AUTHORIZATION']);

        $password = 'buzz';

        $this->withBasicAuth($username, $password);
        $this->assertSame('Basic ' . $callback($username, $password), $this->defaultHeaders['HTTP_AUTHORIZATION']);
    }

    public function testAuthenticationCredentialsAreSensitiveParameters(): void
    {
        $token = (new ReflectionMethod(MakesHttpRequests::class, 'withToken'))->getParameters()[0];
        $password = (new ReflectionMethod(MakesHttpRequests::class, 'withBasicAuth'))->getParameters()[1];

        $this->assertCount(1, $token->getAttributes(SensitiveParameter::class));
        $this->assertCount(1, $password->getAttributes(SensitiveParameter::class));
    }

    public function testWithoutTokenRemovesAuthorizationHeader(): void
    {
        $this->withToken('foobar');
        $this->assertSame('Bearer foobar', $this->defaultHeaders['HTTP_AUTHORIZATION']);

        $this->withoutToken();
        $this->assertArrayNotHasKey('HTTP_AUTHORIZATION', $this->defaultHeaders);
    }

    public function testWithoutAndWithMiddleware(): void
    {
        $this->assertFalse($this->app->has('middleware.disable'));

        $this->withoutMiddleware();
        $this->assertTrue($this->app->has('middleware.disable'));
        $this->assertTrue($this->app->make('middleware.disable'));

        $this->withMiddleware();
        $this->assertFalse($this->app->has('middleware.disable'));
    }

    public function testWithoutMiddlewareIsPublic(): void
    {
        $this->assertTrue((new ReflectionMethod($this, 'withoutMiddleware'))->isPublic());
    }

    public function testWithoutAndWithMiddlewareWithParameter(): void
    {
        $next = function ($request) {
            return $request;
        };

        $this->assertFalse($this->app->bound(MyMiddleware::class));
        $this->assertSame(
            'fooWithMiddleware',
            $this->app->make(MyMiddleware::class)->handle('foo', $next)
        );

        $this->withoutMiddleware(MyMiddleware::class);
        $this->assertTrue($this->app->bound(MyMiddleware::class));
        $this->assertInstanceOf(FakeMiddleware::class, $this->app->make(MyMiddleware::class));

        $this->withMiddleware(MyMiddleware::class);
        $this->assertFalse($this->app->bound(MyMiddleware::class));
        $this->assertSame(
            'fooWithMiddleware',
            $this->app->make(MyMiddleware::class)->handle('foo', $next)
        );
    }

    public function testWithMiddlewareRestoresExistingBinding(): void
    {
        $next = fn (string $request): string => $request;

        $this->app->bind(
            BoundMiddleware::class,
            fn () => new BoundMiddleware('FromBinding')
        );

        $this->withoutMiddleware(BoundMiddleware::class);
        $this->assertInstanceOf(FakeMiddleware::class, $this->app->make(BoundMiddleware::class));

        $this->withMiddleware(BoundMiddleware::class);

        $this->assertTrue($this->app->bound(BoundMiddleware::class));
        $this->assertSame(
            'fooFromBinding',
            $this->app->make(BoundMiddleware::class)->handle('foo', $next)
        );
    }

    public function testWithCookieSetCookie(): void
    {
        $this->withCookie('foo', 'bar');

        $this->assertCount(1, $this->defaultCookies);
        $this->assertSame('bar', $this->defaultCookies['foo']);
    }

    public function testWithCookiesSetsCookiesAndOverwritesPreviousValues(): void
    {
        $this->withCookie('foo', 'bar');
        $this->withCookies([
            'foo' => 'baz',
            'new-cookie' => 'new-value',
        ]);

        $this->assertCount(2, $this->defaultCookies);
        $this->assertSame('baz', $this->defaultCookies['foo']);
        $this->assertSame('new-value', $this->defaultCookies['new-cookie']);
    }

    public function testWithUnencryptedCookieSetCookie(): void
    {
        $this->withUnencryptedCookie('foo', 'bar');

        $this->assertCount(1, $this->unencryptedCookies);
        $this->assertSame('bar', $this->unencryptedCookies['foo']);
    }

    public function testWithUnencryptedCookiesSetsCookiesAndOverwritesPreviousValues(): void
    {
        $this->withUnencryptedCookie('foo', 'bar');
        $this->withUnencryptedCookies([
            'foo' => 'baz',
            'new-cookie' => 'new-value',
        ]);

        $this->assertCount(2, $this->unencryptedCookies);
        $this->assertSame('baz', $this->unencryptedCookies['foo']);
        $this->assertSame('new-value', $this->unencryptedCookies['new-cookie']);
    }

    public function testJsonRequestsSendConfiguredCookies(): void
    {
        EncryptCookies::except('73');
        $this->app->make(Router::class)
            ->post('/cookies', fn (Request $request) => $request->cookies->all())
            ->middleware(EncryptCookies::class);

        $this->postJson('/cookies')->assertExactJson([]);
        $this->withCookies([42 => 'encrypted', 73 => 'overridden'])
            ->withUnencryptedCookies([73 => 'plain'])
            ->postJson('/cookies')
            ->assertExactJson([42 => 'encrypted', 73 => 'plain']);

        $this->withoutMiddleware(EncryptCookies::class)
            ->withUnencryptedCookie('42', 'raw')
            ->withUnencryptedCookies(['nested' => ['key' => 'plain']])
            ->postJson('/cookies')
            ->assertExactJson([42 => 'raw', 73 => 'plain', 'nested' => ['key' => 'plain']]);

        $this->withMiddleware(EncryptCookies::class)
            ->withCookies([42 => 'encrypted again'])
            ->postJson('/cookies')
            ->assertJsonPath('42', 'encrypted again');
    }

    public function testCookieHelperRespectsConfiguredSecureDefault(): void
    {
        config(['session.secure' => true]);

        $cookie = cookie('foo', 'bar');

        $this->assertTrue($cookie->isSecure());
    }

    public function testGetNotFound(): void
    {
        $this->get('/foo')
            ->assertNotFound();
    }

    public function testGetFoundRoute(): void
    {
        $this->app->make(Router::class)->get('/foo', fn () => 'foo');

        $this->get('/foo')
            ->assertSuccessful()
            ->assertSee('foo');
    }

    public function testGetReturnsAfterDeferredRouteWorkCompletes(): void
    {
        DeferredHttpRequestState::reset();

        $this->app->make(Router::class)->get('/deferred-ok', function () {
            Coroutine::defer(function () {
                Coroutine::sleep(0.001);
                DeferredHttpRequestState::$deferredWorkCompleted = true;
            });

            return 'ok';
        });

        $this->get('/deferred-ok')
            ->assertSuccessful()
            ->assertSee('ok');

        $this->assertTrue(DeferredHttpRequestState::$deferredWorkCompleted);
    }

    public function testGetReturnsAfterDeferredRouteWorkCompletesWhenRouteThrowsHttpException(): void
    {
        DeferredHttpRequestState::reset();

        $this->app->make(Router::class)->get('/deferred-abort', function () {
            Coroutine::defer(function () {
                Coroutine::sleep(0.001);
                DeferredHttpRequestState::$deferredWorkCompleted = true;
            });

            abort(404);
        });

        $this->get('/deferred-abort')
            ->assertNotFound();

        $this->assertTrue(DeferredHttpRequestState::$deferredWorkCompleted);
    }

    public function testGetFoundRouteWithTrailingSlash(): void
    {
        $this->app->make(Router::class)->get('/foo', fn () => 'foo');

        $this->get('/foo/')
            ->assertSuccessful()
            ->assertSee('foo');

        $this->assertSame('/home/', $this->get('/foo?next=/home/')->baseRequest->query('next'));
    }

    public function testWithHeaders(): void
    {
        $this->app->make(Router::class)->get('/headers', function (Request $request) {
            return new Response(
                'hello',
                200,
                ['X-Header' => $request->header('X-Header')]
            );
        });

        $this->get('/headers')->assertHeader('X-Header', 'declared');

        $this->withHeaders([
            'x-header' => 'Value',
        ])->get('/headers')
            ->assertSuccessful()
            ->assertHeader('X-Header', 'Value');

        $request = $this->withHeader('x-header', 'second')
            ->withHeader('authorization', 'secret')->withoutToken()
            ->from('/before')->withoutHeader('Referer')
            ->get('/headers', ['X-Header' => 'explicit', 'REMOTE_ADDR' => '192.0.2.1'])
            ->assertHeader('X-Header', 'explicit')->baseRequest;

        $this->assertFalse($request->headers->has('Authorization'));
        $this->assertFalse($request->headers->has('Referer'));
        $this->assertSame('192.0.2.1', $request->ip());
    }

    public function testJsonRequestsExposeTheSameContentHeadersToMiddlewareAndServerReads(): void
    {
        $this->app->make(Router::class)->post('/body', fn () => 'ok');

        $request = $this->postJson('/body', ['name' => 'José'], [
            'HTTP_CONTENT_TYPE' => 'application/vnd.api+json',
        ], JSON_UNESCAPED_UNICODE)->assertOk()->baseRequest;

        $length = (string) strlen($request->getContent());
        $this->assertSame($length, $request->header('Content-Length'));
        $this->assertSame($length, $request->server('CONTENT_LENGTH'));
        $this->assertSame($length, $request->server('HTTP_CONTENT_LENGTH'));
        $this->assertSame('application/vnd.api+json', $request->header('Content-Type'));
        $this->assertSame('application/vnd.api+json', $request->server('CONTENT_TYPE'));
        $this->assertSame('application/vnd.api+json', $request->server('HTTP_CONTENT_TYPE'));
    }

    public function testCallPropagatesFinishedRequestToParentCoroutine(): void
    {
        $this->app->make(Router::class)->get('/hello', fn () => 'hello world');

        $this->call('GET', 'hello?foo=bar')->assertSuccessful();

        $this->assertSame('http://localhost/hello?foo=bar', url()->full());
        $this->assertSame('http://localhost/hello', url()->current());
        $this->assertSame(['foo' => 'bar'], request()->all());
    }

    public function testCallDispatchesHttpServerLifecycleBeforeTermination(): void
    {
        $order = [];
        $events = $this->app->make('events');

        foreach ([RequestReceived::class, RequestHandled::class, ResponseSent::class] as $eventClass) {
            $events->listen($eventClass, function (object $event) use (&$order): void {
                $order[] = $event::class;
            });
        }

        TerminatingMiddleware::$callback = function () use (&$order): void {
            $order[] = 'terminate';
        };

        $this->app->make(Router::class)
            ->get('/lifecycle', fn () => 'ok')
            ->middleware(TerminatingMiddleware::class);

        $this->get('/lifecycle')->assertOk();

        $this->assertSame([
            RequestReceived::class,
            RequestHandled::class,
            ResponseSent::class,
            'terminate',
        ], $order);
    }

    public function testCallPropagatesFlashedInputToParentCoroutine(): void
    {
        $this->app->make(Router::class)
            ->get('/web/hello', function () {
                $request = request()->merge(['name' => 'test-old-value']);
                $request->flash();

                return 'hello world';
            })->middleware('web');

        $response = $this->call('GET', 'web/hello');

        $response->assertSuccessful();
        $response->assertSessionHasInput('name', 'test-old-value');
        $this->assertSame('test-old-value', old('name'));
    }

    public function testRequestWithoutSessionClearsPriorSessionContext(): void
    {
        $router = $this->app->make(Router::class);
        $router->get('/with-session', function () {
            session()->put('name', 'Taylor');

            return 'session';
        })->middleware('web');
        $router->get('/without-session', fn () => 'no session');

        $this->get('/with-session')->assertOk();

        $session = CoroutineContext::get(Store::CONTEXT_KEY);
        $this->assertInstanceOf(Store::class, $session);

        $sessionKeys = [
            Store::CONTEXT_KEY,
            Store::STATE_CONTEXT_KEY_PREFIX . spl_object_id($session),
        ];

        foreach ($sessionKeys as $sessionKey) {
            $this->assertTrue(CoroutineContext::has($sessionKey));
        }

        $this->get('/without-session')->assertOk();

        foreach ($sessionKeys as $sessionKey) {
            $this->assertFalse(CoroutineContext::has($sessionKey));
        }
    }

    public function testReadOnlySessionChangesDoNotCarryIntoTheNextRequest(): void
    {
        $router = $this->app->make(Router::class);
        $router->get('/read-only', function (): string {
            session()->put('name', 'Taylor');
            session()->regenerate();

            return 'read-only';
        })->middleware('web')->readOnlySession();
        $router->get('/writable', fn (): string => session('name', 'absent'))->middleware('web');

        $this->withSession(['team' => 'Hypervel']);
        $sessionId = session()->getId();

        $this->get('/read-only')->assertOk();

        $this->assertSame($sessionId, session()->getId());

        $this->get('/writable')->assertContent('absent');

        $stored = json_decode($this->app->make('session')->driver()->getHandler()->read(session()->getId()), true);
        $this->assertSame('Hypervel', $stored['team']);
    }

    public function testAssertSessionHasErrors(): void
    {
        $this->app->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHasErrors(['foo']);
    }

    public function testAssertJsonSerializedSessionHasErrors(): void
    {
        $handler = new ArraySessionHandler(1);
        $store = new Store('test-session', $handler, serialization: 'json');

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $store->save();

        $store = new Store('test-session', $handler, $store->getId(), 'json');
        $store->start();
        $this->app->instance('session.store', $store);

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHasErrors(['foo']);
    }

    public function testAssertSessionDoesntHaveErrors(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this->app->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionDoesntHaveErrors(['foo']);
    }

    public function testAssertSessionHasNoErrors(): void
    {
        $this->app->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $errorBag->put('some-other-bag', new MessageBag([
            'bar' => [
                'bar is required',
            ],
        ]));

        $response = TestResponse::fromBaseResponse(new Response);
        $caughtException = null;

        try {
            $response->assertSessionHasNoErrors();
        } catch (AssertionFailedError $exception) {
            $caughtException = $exception;
        }

        $this->assertInstanceOf(AssertionFailedError::class, $caughtException);
        $this->assertStringContainsString('foo is required', $caughtException->getMessage());
        $this->assertStringContainsString('bar is required', $caughtException->getMessage());
    }

    public function testAssertSessionHas(): void
    {
        $this->app->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'value');
        $store->put('bar', 'value');

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHas('foo');
        $response->assertSessionHas('bar');
        $response->assertSessionHas(['foo', 'bar']);
    }

    public function testAssertSessionMissing(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this->app->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'value');

        $response = TestResponse::fromBaseResponse(new Response);
        $response->assertSessionMissing('foo');
    }

    public function testAssertSessionHasInput(): void
    {
        $this->app->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('_old_input', [
            'foo' => 'value',
            'bar' => 'value',
        ]);

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHasInput('foo');
        $response->assertSessionHasInput('foo', 'value');
        $response->assertSessionHasInput('bar');
        $response->assertSessionHasInput('bar', 'value');
        $response->assertSessionHasInput(['foo', 'bar']);
        $response->assertSessionHasInput('foo', function ($value) {
            return $value === 'value';
        });
    }

    public function testRequestsTerminateInOrderAcrossARedirect(): void
    {
        $router = $this->app->make(Registrar::class);

        $callOrder = [];
        TerminatingMiddleware::$callback = function ($request) use (&$callOrder) {
            $callOrder[] = $request->path();
        };

        $router->get('from', function () {
            return new RedirectResponse('http://localhost/to');
        })->middleware(TerminatingMiddleware::class);

        $router->get('to', function () {
            return 'OK';
        })->middleware(TerminatingMiddleware::class);

        $this->get('from')->assertRedirect('/to');
        $this->get('/to')->assertOk();

        $this->assertEquals(['from', 'to'], $callOrder);
    }

    public function testTheNextRequestConsumesFlashDataAndSyncsTheSessionToTheTest(): void
    {
        $router = $this->app->make(Router::class);
        $router->post('/save', fn (): RedirectResponse => redirect('/saved')->with('status', 'saved'))->middleware('web');
        $router->get('/saved', fn (): string => session('status', 'absent'))->middleware('web');

        $this->post('/save')->assertRedirect('/saved');
        $this->get('/saved')
            ->assertContent('saved')
            ->assertSessionMissing('status');
    }

    public function testQuerySendsRequestBodyUsingQueryMethod(): void
    {
        $router = $this->app->make(Registrar::class);

        $router->match(['QUERY'], 'search', static function (Request $request): array {
            return [
                'method' => $request->method(),
                'filter' => $request->input('filter'),
                'post' => $request->post('filter'),
                'query' => $request->query('filter'),
            ];
        });

        $this->query('search', ['filter' => 'active'])
            ->assertOk()
            ->assertExactJson([
                'method' => 'QUERY',
                'filter' => 'active',
                'post' => 'active',
                'query' => null,
            ]);
    }

    public function testQueryJsonSendsJsonRequestBodyUsingQueryMethod(): void
    {
        $router = $this->app->make(Registrar::class);

        $router->match(['QUERY'], 'search', static function (Request $request): array {
            return [
                'method' => $request->method(),
                'isJson' => $request->isJson(),
                'filter' => $request->input('filter'),
            ];
        });

        $this->queryJson('search', ['filter' => 'active'])
            ->assertOk()
            ->assertExactJson([
                'method' => 'QUERY',
                'isJson' => true,
                'filter' => 'active',
            ]);
    }

    public function testWithPrecognition(): void
    {
        $this->withPrecognition();
        $this->assertSame('true', $this->defaultHeaders['HTTP_PRECOGNITION']);

        $this->app->make(Registrar::class)
            ->get('test-route', fn () => 'ok')->middleware(HandlePrecognitiveRequests::class);
        $this->get('test-route')
            ->assertStatus(204)
            ->assertHeader('Precognition', 'true')
            ->assertHeader('Precognition-Success', 'true');
    }

    public function testCreateTestResponsePassesLoggedExceptionCollection(): void
    {
        $this->app->make(Registrar::class)
            ->get('test-route', fn () => 'ok');

        $response = $this->get('test-route');

        $this->assertInstanceOf(LoggedExceptionCollection::class, $response->exceptions);
    }

    public function testCreateTestResponseUsesContainerBoundExceptionCollection(): void
    {
        $collection = new LoggedExceptionCollection;
        $this->app->instance(LoggedExceptionCollection::class, $collection);

        $this->app->make(Registrar::class)
            ->get('test-route', fn () => 'ok');

        $response = $this->get('test-route');

        $this->assertSame($collection, $response->exceptions);
    }
}

class MyMiddleware
{
    public function handle($request, $next)
    {
        return $next($request . 'WithMiddleware');
    }
}

class BoundMiddleware
{
    public function __construct(private readonly string $suffix)
    {
    }

    public function handle(string $request, callable $next): mixed
    {
        return $next($request . $this->suffix);
    }
}

class TerminatingMiddleware
{
    public static $callback;

    public function handle($request, $next)
    {
        return $next($request);
    }

    public function terminate($request, $response)
    {
        call_user_func(static::$callback, $request, $response);
    }
}

class DeferredHttpRequestState
{
    public static bool $deferredWorkCompleted = false;

    public static function reset(): void
    {
        self::$deferredWorkCompleted = false;
    }
}
