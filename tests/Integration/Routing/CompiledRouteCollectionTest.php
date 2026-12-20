<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Routing;

use ArrayIterator;
use Hypervel\Http\Request;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\Routing\CompiledRouteCollection;
use Hypervel\Routing\Route;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\Router;
use Hypervel\Support\Arr;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Swoole\Http\Request as SwooleRequest;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\RequestContext as SymfonyRequestContext;

use function explode;

class CompiledRouteCollectionTest extends TestCase
{
    protected RouteCollection $routeCollection;

    protected Router $router;

    protected function setUp(): void
    {
        parent::setUp();

        $this->router = $this->app->make('router');

        $this->routeCollection = new RouteCollection;
    }

    protected function tearDown(): void
    {
        unset($this->routeCollection, $this->router);

        parent::tearDown();
    }

    protected function collection(): CompiledRouteCollection
    {
        return $this->routeCollection->toCompiledRouteCollection($this->router, $this->app);
    }

    public function testRouteCollectionCanAddRoute(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo', [
            'uses' => 'FooController@index',
            'as' => 'foo_index',
        ]));

        $this->assertCount(1, $this->collection());
    }

    public function testRouteCollectionAddReturnsTheRoute(): void
    {
        $outputRoute = $this->collection()->add($inputRoute = $this->newRoute('GET', 'foo', [
            'uses' => 'FooController@index',
            'as' => 'foo_index',
        ]));

        $this->assertInstanceOf(Route::class, $outputRoute);
        $this->assertEquals($inputRoute, $outputRoute);
    }

    public function testRouteCollectionCanRetrieveByName(): void
    {
        $this->routeCollection->add($routeIndex = $this->newRoute('GET', 'foo/index', [
            'uses' => 'FooController@index',
            'as' => 'route_name',
        ]));

        $routes = $this->collection();

        $this->assertSame('route_name', $routeIndex->getName());
        $this->assertSame('route_name', $routes->getByName('route_name')->getName());
        $this->assertEquals($routeIndex, $routes->getByName('route_name'));
    }

    public function testRouteCollectionCanRetrieveByAction(): void
    {
        $this->routeCollection->add($routeIndex = $this->newRoute('GET', 'foo/index', $action = [
            'uses' => 'FooController@index',
        ]));

        $route = $this->collection()->getByAction('FooController@index');

        $this->assertSame($action, Arr::except($routeIndex->getAction(), 'as'));
        $this->assertSame($action, Arr::except($route->getAction(), 'as'));
    }

    #[TestWith(['FooController', 'FooController'])]
    #[TestWith(['\FooController', '\FooController'])]
    #[TestWith(['FooController', '\FooController'])]
    #[TestWith(['\FooController', 'FooController'])]
    public function testCompiledAndNonCompiledUrlResolutionHasSamePrecedenceForActions(string $firstController, string $secondController): void
    {
        $this->router->get('/foo/{bar}', [$firstController, 'show']);
        $this->router->get('/foo/{bar}/{baz}', [$secondController, 'show']);

        $this->assertSame('foo/{bar}', $this->router->getRoutes()->getByAction('FooController@show')->uri);

        $this->router->getRoutes()->refreshActionLookups();

        $this->assertSame('foo/{bar}', $this->router->getRoutes()->getByAction('FooController@show')->uri);

        $this->router->setCompiledRoutes($this->router->getRoutes()->compile());
        $this->assertSame('foo/{bar}', $this->app->make('router')->getRoutes()->getByAction('FooController@show')->uri);
    }

    public function testCompiledAndNonCompiledUrlResolutionHasSamePrecedenceForNames(): void
    {
        $this->router->get('/foo/{bar}', ['FooController', 'show'])->name('foo.show');
        $this->router->get('/foo/{bar}/{baz}', ['FooController', 'show'])->name('foo.show');
        $this->router->getRoutes()->refreshNameLookups();

        $this->assertSame('foo/{bar}', $this->router->getRoutes()->getByName('foo.show')->uri);
    }

    public function testRouteCollectionCanGetIterator(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo/index', [
            'uses' => 'FooController@index',
            'as' => 'foo_index',
        ]));

        $this->assertInstanceOf(ArrayIterator::class, $this->collection()->getIterator());
    }

    public function testRouteCollectionCanGetIteratorWhenEmpty(): void
    {
        $routes = $this->collection();

        $this->assertCount(0, $routes);
        $this->assertInstanceOf(ArrayIterator::class, $routes->getIterator());
    }

    public function testRouteCollectionCanGetIteratorWhenRoutesAreAdded(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo/index', [
            'uses' => 'FooController@index',
            'as' => 'foo_index',
        ]));

        $routes = $this->collection();

        $this->assertCount(1, $routes);

        $this->routeCollection->add($this->newRoute('GET', 'bar/show', [
            'uses' => 'BarController@show',
            'as' => 'bar_show',
        ]));

        $routes = $this->collection();

        $this->assertCount(2, $routes);

        $this->assertInstanceOf(ArrayIterator::class, $routes->getIterator());
    }

    public function testRouteCollectionCanHandleSameRoute(): void
    {
        $this->routeCollection->add($routeIndex = $this->newRoute('GET', 'foo/index', [
            'uses' => 'FooController@index',
            'as' => 'foo_index',
        ]));

        $routes = $this->collection();

        $this->assertCount(1, $routes);

        // Add exactly the same route
        $this->routeCollection->add($routeIndex);

        $routes = $this->collection();

        $this->assertCount(1, $routes);

        // Add a non-existing route
        $this->routeCollection->add($this->newRoute('GET', 'bar/show', [
            'uses' => 'BarController@show',
            'as' => 'bar_show',
        ]));

        $routes = $this->collection();

        $this->assertCount(2, $routes);
    }

    public function testRouteCollectionCanGetAllRoutes(): void
    {
        $this->routeCollection->add($routeIndex = $this->newRoute('GET', 'foo/index', [
            'uses' => 'FooController@index',
            'as' => 'foo_index',
        ]));
        $this->routeCollection->add($routeShow = $this->newRoute('GET', 'foo/show', [
            'uses' => 'FooController@show',
            'as' => 'foo_show',
        ]));
        $this->routeCollection->add($routeNew = $this->newRoute('POST', 'bar', [
            'uses' => 'BarController@create',
            'as' => 'bar_create',
        ]));

        $allRoutes = [
            $routeIndex,
            $routeShow,
            $routeNew,
        ];
        $this->assertEquals($allRoutes, $this->collection()->getRoutes());
    }

    public function testRouteCollectionCanGetRoutesByName(): void
    {
        $routesByName = [
            'foo_index' => $this->newRoute('GET', 'foo/index', [
                'uses' => 'FooController@index',
                'as' => 'foo_index',
            ]),
            'foo_show' => $this->newRoute('GET', 'foo/show', [
                'uses' => 'FooController@show',
                'as' => 'foo_show',
            ]),
            'bar_create' => $this->newRoute('POST', 'bar', [
                'uses' => 'BarController@create',
                'as' => 'bar_create',
            ]),
        ];

        $this->routeCollection->add($routesByName['foo_index']);
        $this->routeCollection->add($routesByName['foo_show']);
        $this->routeCollection->add($routesByName['bar_create']);

        $this->assertEquals($routesByName, $this->collection()->getRoutesByName());
    }

    public function testRouteCollectionCanGetRoutesByMethod(): void
    {
        $routes = [
            'foo_index' => $this->newRoute('GET', 'foo/index', [
                'uses' => 'FooController@index',
                'as' => 'foo_index',
            ]),
            'foo_show' => $this->newRoute('GET', 'foo/show', [
                'uses' => 'FooController@show',
                'as' => 'foo_show',
            ]),
            'bar_create' => $this->newRoute('POST', 'bar', [
                'uses' => 'BarController@create',
                'as' => 'bar_create',
            ]),
        ];

        $this->routeCollection->add($routes['foo_index']);
        $this->routeCollection->add($routes['foo_show']);
        $this->routeCollection->add($routes['bar_create']);

        $this->assertEquals([
            'GET' => [
                'foo/index' => $routes['foo_index'],
                'foo/show' => $routes['foo_show'],
            ],
            'HEAD' => [
                'foo/index' => $routes['foo_index'],
                'foo/show' => $routes['foo_show'],
            ],
            'POST' => [
                'bar' => $routes['bar_create'],
            ],
        ], $this->collection()->getRoutesByMethod());
    }

    public function testRouteCollectionCleansUpOverwrittenRoutes(): void
    {
        // Create two routes with the same path and method.
        $routeA = $this->newRoute('GET', 'product', ['controller' => 'View@view', 'as' => 'routeA']);
        $routeB = $this->newRoute('GET', 'product', ['controller' => 'OverwrittenView@view', 'as' => 'overwrittenRouteA']);

        $this->routeCollection->add($routeA);
        $this->routeCollection->add($routeB);

        // Check if the lookups of $routeA and $routeB are there.
        $this->assertEquals($routeA, $this->routeCollection->getByName('routeA'));
        $this->assertEquals($routeA, $this->routeCollection->getByAction('View@view'));
        $this->assertEquals($routeB, $this->routeCollection->getByName('overwrittenRouteA'));
        $this->assertEquals($routeB, $this->routeCollection->getByAction('OverwrittenView@view'));

        $routes = $this->collection();

        // The lookups of $routeA should not be there anymore, because they are no longer valid.
        $this->assertNull($routes->getByName('routeA'));
        $this->assertNull($routes->getByAction('View@view'));
        // The lookups of $routeB are still there.
        $this->assertEquals($routeB, $routes->getByName('overwrittenRouteA'));
        $this->assertEquals($routeB, $routes->getByAction('OverwrittenView@view'));
    }

    public function testMatchingThrowsNotFoundExceptionWhenRouteIsNotFound(): void
    {
        $this->routeCollection->add($this->newRoute('GET', '/', ['uses' => 'FooController@index']));

        $this->expectException(NotFoundHttpException::class);

        $this->collection()->match(Request::create('/foo'));
    }

    public function testMatchingNeverAnswersMethodNotAllowedForPathsTheCompiledMatcherRefuses(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', 'files/{path}', ['uses' => 'FooController@index', 'as' => 'files'])->where('path', '.*')
        );

        $routes = $this->collection();

        foreach (['/files/a%2f..%2fb.txt', '/files/a/./b.txt'] as $uri) {
            try {
                $routes->match(Request::create($uri));
                $this->fail("Expected NotFoundHttpException for [{$uri}].");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[TestWith(['account', 'account'])]
    #[TestWith(['secure/{resource}', 'secure/report'])]
    public function testMatchingRespectsHttpsOnlyRoutes(string $uri, string $path): void
    {
        $this->routeCollection->add($this->newRoute('GET', $uri, ['https', 'uses' => 'FooController@index', 'as' => 'account']));

        $routes = $this->collection();

        $this->assertSame('account', $routes->match(Request::create('https://localhost/' . $path))->getName());

        $this->expectException(NotFoundHttpException::class);

        $routes->match(Request::create('http://localhost/' . $path));
    }

    public function testMatchingRespectsHttpOnlyRoutes(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'account', ['http', 'uses' => 'FooController@index', 'as' => 'account']));

        $routes = $this->collection();

        $this->assertSame('account', $routes->match(Request::create('http://localhost/account'))->getName());

        $this->expectException(NotFoundHttpException::class);

        $routes->match(Request::create('https://localhost/account'));
    }

    public function testMatchingThrowsMethodNotAllowedHttpExceptionWhenMethodIsNotAllowed(): void
    {
        $this->routeCollection->add($this->newRoute('GET', '/foo', ['uses' => 'FooController@index']));

        try {
            $this->collection()->match(Request::create('/foo', 'POST'));
            $this->fail('Expected the compiled route to reject the POST method.');
        } catch (MethodNotAllowedHttpException $exception) {
            $this->assertSame('GET, HEAD', $exception->getHeaders()['Allow']);
        }
    }

    public function testOptionsRequestUsesCompiledAllowedMethods(): void
    {
        $this->routeCollection->add($this->newRoute('GET', '/foo', ['uses' => 'FooController@index']));

        $route = $this->collection()->match(Request::create('/foo', 'OPTIONS'));

        $this->assertSame(['OPTIONS'], $route->methods());
    }

    #[TestWith([['GET'], ['POST'], ['GET', 'HEAD', 'POST']])]
    #[TestWith([['POST'], ['GET'], ['GET', 'HEAD', 'POST']])]
    #[TestWith([['GET', 'PROPFIND'], ['GET', 'PATCH'], ['GET', 'HEAD', 'PATCH', 'PROPFIND']])]
    public function testAllowIncludesCachedAndRuntimeMethods(array $cached, array $runtime, array $expected): void
    {
        $this->routeCollection->add($this->newRoute($cached, 'orders', ['uses' => 'FooController@index']));
        $this->router->setCompiledRoutes($this->routeCollection->compile());
        $routes = $this->router->getRoutes();
        $routes->add($this->newRoute($runtime, 'orders', ['uses' => 'FooController@store']));

        try {
            $routes->match(Request::create('/orders', 'DELETE'));
            $this->fail('Expected the route to reject DELETE.');
        } catch (MethodNotAllowedHttpException $exception) {
            $this->assertEqualsCanonicalizing($expected, explode(', ', $exception->getHeaders()['Allow']));
        }

        $response = $this->router->dispatch(Request::create('/orders', 'OPTIONS'));
        $this->assertEqualsCanonicalizing($expected, explode(',', $response->headers->get('Allow')));
    }

    public function testOptionsIncludesOnlyMethodsOnTheReceivingListener(): void
    {
        $this->routeCollection->add($this->newRoute('OPTIONS', 'orders', ['uses' => 'FooController@index', 'as' => 'options'])->port(8001));
        $this->routeCollection->add($this->newRoute('GET', 'orders/{id}', ['uses' => 'FooController@show'])->where('id', '[0-9]+'));
        $this->router->setCompiledRoutes($this->routeCollection->compile());
        $routes = $this->router->getRoutes();
        $routes->add($this->newRoute('POST', 'orders/{id?}', ['uses' => 'FooController@store']));
        $routes->add($this->newRoute('GET', 'orders/{id}', ['uses' => 'FooController@show'])->where('id', '[a-z]+'));

        $this->assertSame('options', $routes->match(Request::create('http://localhost:8001/orders', 'OPTIONS'))->getName());
        $this->assertSame('POST', $this->router->dispatch(Request::create('http://localhost:8000/orders', 'OPTIONS'))->headers->get('Allow'));
        $this->assertEqualsCanonicalizing(
            ['GET', 'HEAD', 'POST'],
            explode(',', $this->router->dispatch(Request::create('http://localhost:8000/orders/7', 'OPTIONS'))->headers->get('Allow'))
        );
    }

    public function testMatchingRouteWithSameDynamicallyAddedRouteAlwaysMatchesCachedOneFirst(): void
    {
        $this->routeCollection->add(
            $route = $this->newRoute('GET', '/', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $routes = $this->collection();

        $routes->add($this->newRoute('GET', '/', ['uses' => 'FooController@index', 'as' => 'bar']));

        $this->assertSame('foo', $routes->match(Request::create('/', 'GET'))->getName());
    }

    public function testMatchingFindsRouteWithDifferentMethodDynamically(): void
    {
        $this->routeCollection->add($this->newRoute('GET', '/foo', ['uses' => 'FooController@index']));

        $routes = $this->collection();

        $routes->add($route = $this->newRoute('POST', '/foo', ['uses' => 'FooController@index']));

        $this->assertSame($route, $routes->match(Request::create('/foo', 'POST')));
    }

    public function testMatchingWildcardFromCompiledRoutesAlwaysTakesPrecedent(): void
    {
        $this->routeCollection->add(
            $route = $this->newRoute('GET', '{wildcard}', ['uses' => 'FooController@index', 'as' => 'foo'])
                ->where('wildcard', '.*')
        );

        $routes = $this->collection();

        $routes->add(
            $this->newRoute('GET', '{wildcard}', ['uses' => 'FooController@index', 'as' => 'bar'])
                ->where('wildcard', '.*')
        );

        $this->assertSame('foo', $routes->match(Request::create('/foo', 'GET'))->getName());
    }

    public function testCompiledMatchBindsPathParametersAndOriginalValues(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/users/{user}/posts/{post}', [
                'uses' => 'FooController@index',
                'as' => 'posts.show',
            ])
        );

        $route = $this->collection()->match(Request::create('/users/12/posts/34', 'GET'));

        $this->assertSame(['user' => '12', 'post' => '34'], $route->parameters());
        $this->assertSame(['user' => '12', 'post' => '34'], $route->originalParameters());

        $route->setParameter('user', 'changed');

        $this->assertSame(['user' => 'changed', 'post' => '34'], $route->parameters());
        $this->assertSame(['user' => '12', 'post' => '34'], $route->originalParameters());
    }

    public function testCompiledMatchesKeepMethodsAndParametersSeparateAcrossRequests(): void
    {
        foreach (['GET', 'POST', 'PROPFIND'] as $method) {
            $this->routeCollection->add($this->newRoute($method, '/items/{id}', [
                'uses' => 'ItemController@handle',
                'as' => $method,
            ]));
        }

        $routes = $this->collection();

        foreach (['GET', 'POST', 'PROPFIND', 'HEAD', 'GET'] as $id => $method) {
            $request = StaticMatchTrackingRequest::create("/items/{$id}", $method);
            $route = $routes->match($request);

            $this->assertSame($method === 'HEAD' ? 'GET' : $method, $route->getName());
            $this->assertSame((string) $id, $route->parameter('id'));
            $this->assertSame(1, $request->hostReads);
        }
    }

    public function testCompiledMatchBindsEmptyParameterState(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/status', [
                'uses' => 'FooController@index',
                'as' => 'status',
            ])
        );

        $route = $this->collection()->match(Request::create('/status', 'GET'));

        $this->assertTrue($route->hasParameters());
        $this->assertSame([], $route->parameters());
        $this->assertSame([], $route->originalParameters());

        $route->setParameter('runtime', 'value');

        $this->assertSame(['runtime' => 'value'], $route->parameters());
        $this->assertSame([], $route->originalParameters());

        $route->forgetParameter('runtime');

        $this->assertSame([], $route->parameters());
    }

    public function testUnconstrainedStaticMatchPreservesHostValidation(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/status', [
                'uses' => 'FooController@index',
                'as' => 'status',
            ])
        );

        $request = StaticMatchTrackingRequest::create('/status', 'GET');
        $route = $this->collection()->match($request);

        $this->assertSame('status', $route->getName());
        $this->assertSame(1, $request->hostReads);
    }

    public function testUnconstrainedStaticMatchRejectsAnInvalidHost(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/status', [
                'uses' => 'FooController@index',
                'as' => 'status',
            ])
        );
        $request = Request::create('/status', 'GET');
        $request->headers->set('HOST', 'invalid host');

        $this->expectException(SuspiciousOperationException::class);

        $this->collection()->match($request);
    }

    public function testEncodedStaticLiteralsUseSymfonyMatchingSemantics(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/literal%20segment', [
                'uses' => 'FooController@index',
                'as' => 'encoded-literal',
            ])
        );

        foreach ([$this->routeCollection, $this->collection()] as $routes) {
            try {
                $routes->match(Request::create('/literal%20segment', 'GET'));
                $this->fail('Expected the raw encoded literal request to be rejected.');
            } catch (NotFoundHttpException) {
            }

            $route = $routes->match(Request::create('/literal%2520segment', 'GET'));

            $this->assertSame('encoded-literal', $route->getName());
        }
    }

    public function testStaticCompiledFallbackYieldsToDynamicNonFallbackRoute(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/status', [
                'uses' => 'FooController@index',
                'as' => 'compiled-fallback',
            ])->fallback()
        );
        $routes = $this->collection();
        $routes->add(
            $this->newRoute('GET', '/status', [
                'uses' => 'FooController@index',
                'as' => 'dynamic',
            ])
        );

        $this->assertSame(
            'dynamic',
            $routes->match(Request::create('/status', 'GET'))->getName()
        );
    }

    public function testCompiledMatchUsesAnOverriddenRouteBindMethod(): void
    {
        $router = new BindTrackingRouter($this->app->make('events'), $this->app);
        $routes = new RouteCollection;
        $routes->add($router->newRoute('GET', '/users/{user}', [
            'uses' => 'FooController@index',
            'as' => 'users.show',
        ]));

        $route = $routes
            ->toCompiledRouteCollection($router, $this->app)
            ->match(Request::create('/users/42', 'GET'));

        $this->assertInstanceOf(BindTrackingRoute::class, $route);
        $this->assertSame(1, $route->bindCalls);
        $this->assertSame(['user' => '42'], $route->parameters());
    }

    public function testCompiledMatchBindsDomainAndPathParameters(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/users/{user}', [
                'uses' => 'FooController@index',
                'as' => 'tenant.users.show',
                'domain' => '{tenant}.example.com',
            ])
        );

        $route = $this->collection()->match(
            Request::create('https://hypervel.example.com/users/42', 'GET')
        );

        $this->assertSame(['tenant' => 'hypervel', 'user' => '42'], $route->parameters());
        $this->assertSame(['tenant' => 'hypervel', 'user' => '42'], $route->originalParameters());
    }

    public function testCompiledConditionReceivesCompleteRequestContext(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/conditional', [
                'uses' => 'FooController@index',
                'as' => 'conditional',
            ])
        );

        $compiled = $this->routeCollection->compile();
        $compiled['compiled'][1]['/conditional'][0][6] = -1;
        $compiled['compiled'][4] = static fn (
            int $condition,
            SymfonyRequestContext $context
        ): bool => $condition === -1
            && $context->getQueryString() === 'token=1'
            && $context->getPathInfo() === '/conditional';
        $collection = (new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']))
            ->setRouter($this->router)
            ->setContainer($this->app);

        $this->assertSame(
            'conditional',
            $collection->match(Request::create('/conditional?token=1'))->getName()
        );
        // Conditions see the trimmed path that is matched, as Laravel's trimmed matching request gives them.
        $this->assertSame(
            'conditional',
            $collection->match(Request::create('/conditional/?token=1'))->getName()
        );

        // A runtime route used to trigger a second scan that ignored the compiled condition.
        $collection->add($this->newRoute('POST', '/other', ['uses' => 'FooController@store']));

        $this->expectException(NotFoundHttpException::class);

        $collection->match(Request::create('/conditional?token=2'));
    }

    public function testCompiledMatchAppliesOptionalParameterDefaults(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/reports/{period?}', [
                'uses' => 'FooController@index',
                'as' => 'reports.show',
            ])->defaults('period', 'current')
        );

        $route = $this->collection()->match(Request::create('/reports', 'GET'));

        $this->assertSame(['period' => 'current'], $route->parameters());
        $this->assertSame(['period' => 'current'], $route->originalParameters());
    }

    public function testCompiledMatchKeepsUriParameterOrderWhenDefaultsArePresent(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/reports/{category}/{period?}', [
                'uses' => 'FooController@index',
                'as' => 'reports.category',
            ])->defaults('period', 'current')
        );

        $route = $this->collection()->match(Request::create('/reports/sales', 'GET'));

        $this->assertSame(
            ['category' => 'sales', 'period' => 'current'],
            $route->parameters()
        );
    }

    public function testCompiledMatchAppliesDefaultsWithoutUriParameters(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/reports', [
                'uses' => 'FooController@index',
                'as' => 'reports.index',
            ])->defaults('format', 'summary')
        );

        $route = $this->collection()->match(Request::create('/reports', 'GET'));

        $this->assertSame(['format' => 'summary'], $route->parameters());
        $this->assertSame(['format' => 'summary'], $route->originalParameters());
    }

    public function testMatchingDynamicallyAddedRoutesTakePrecedenceOverFallbackRoutes(): void
    {
        $this->routeCollection->add($this->fallbackRoute(['uses' => 'FooController@index']));
        $this->routeCollection->add(
            $this->newRoute('GET', '/foo/{id}', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $routes = $this->collection();

        $routes->add($this->newRoute('GET', '/bar/{id}', ['uses' => 'FooController@index', 'as' => 'bar']));

        $this->assertSame('bar', $routes->match(Request::create('/bar/1', 'GET'))->getName());
    }

    public function testMatchingFallbackRouteCatchesAll(): void
    {
        $this->routeCollection->add($this->fallbackRoute(['uses' => 'FooController@index', 'as' => 'fallback']));
        $this->routeCollection->add(
            $this->newRoute('GET', '/foo/{id}', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $routes = $this->collection();

        $routes->add($this->newRoute('GET', '/bar/{id}', ['uses' => 'FooController@index', 'as' => 'bar']));

        $route = $routes->match(Request::create('/baz/1', 'GET'));

        $this->assertSame('fallback', $route->getName());
        $this->assertSame(['fallbackPlaceholder' => 'baz/1'], $route->parameters());
    }

    public function testMatchingCachedFallbackTakesPrecedenceOverDynamicFallback(): void
    {
        $this->routeCollection->add($this->fallbackRoute(['uses' => 'FooController@index', 'as' => 'fallback']));

        $routes = $this->collection();

        $routes->add($this->fallbackRoute(['uses' => 'FooController@index', 'as' => 'dynamic_fallback']));

        $this->assertSame('fallback', $routes->match(Request::create('/baz/1', 'GET'))->getName());
    }

    public function testExplicitCachedOptionsFallbackWinsOverAutomaticOptions(): void
    {
        $this->routeCollection->add(
            $this->newRoute('OPTIONS', '{page}', ['uses' => 'FooController@index', 'as' => 'options'])
                ->where('page', '.*')->fallback()
        );
        $routes = $this->collection();
        $routes->add($this->newRoute('POST', 'orders', ['uses' => 'FooController@store']));

        $route = $routes->match(Request::create('/orders', 'OPTIONS'));

        $this->assertSame('options', $route->getName());
        $this->assertSame('orders', $route->parameter('page'));
    }

    public function testMatchingCachedFallbackTakesPrecedenceOverDynamicRouteWithWrongMethod(): void
    {
        $this->routeCollection->add($this->fallbackRoute(['uses' => 'FooController@index', 'as' => 'fallback']));

        $routes = $this->collection();

        $routes->add($this->newRoute('POST', '/bar/{id}', ['uses' => 'FooController@index', 'as' => 'bar']));

        $this->assertSame('fallback', $routes->match(Request::create('/bar/1', 'GET'))->getName());
    }

    public function testSlashPrefixIsProperlyHandled(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'prefix' => '/']));

        $route = $this->collection()->getByAction('FooController@index');

        $this->assertSame('foo/bar', $route->uri());
    }

    public function testRouteWithoutNamespaceIsFound(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo/bar', ['controller' => '\App\FooController']));

        $route = $this->collection()->getByAction('App\FooController');

        $this->assertSame('foo/bar', $route->uri());
    }

    public function testGroupPrefixAndRoutePrefixAreProperlyHandled(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'prefix' => '{locale}'])->prefix('pre'));

        $route = $this->collection()->getByAction('FooController@index');

        $this->assertSame('pre/{locale}', $route->getPrefix());
    }

    public function testGroupGenerateNameForDuplicateRouteNamesThatEndWithDot(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'foo', ['uses' => 'FooController@index'])->name('foo.'));
        $this->routeCollection->add($route = $this->newRoute('GET', 'bar', ['uses' => 'BarController@index'])->name('foo.'));

        $routes = $this->collection();

        $this->assertSame('BarController@index', $routes->match(Request::create('/bar', 'GET'))->getAction()['uses']);
    }

    public function testRouteBindingsAreProperlySaved(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'posts/{post:slug}/show', [
            'uses' => 'FooController@index',
            'prefix' => 'profile/{user:username}',
            'as' => 'foo',
        ]));

        $route = $this->collection()->getByName('foo');

        $this->assertSame('profile/{user}/posts/{post}/show', $route->uri());
        $this->assertSame(['user' => 'username', 'post' => 'slug'], $route->bindingFields());
    }

    public function testScopedResourceKeepsDomainAndPrefixBindingFields(): void
    {
        $this->router->setRoutes($this->routeCollection);
        $this->router->group(['domain' => '{team:code}.example.test', 'prefix' => '{author:slug}'], function () {
            $this->router->resource('posts', 'PostController')->only('show')->scoped(['post' => 'uuid']);
        });

        $route = $this->collection()->match(Request::create('https://writers.example.test/alice/posts/abc'));

        $this->assertSame(['team' => 'writers', 'author' => 'alice', 'post' => 'abc'], $route->parameters());
        $this->assertSame('code', $route->bindingFieldFor('team'));
        $this->assertSame('slug', $route->bindingFieldFor('author'));
        $this->assertSame('uuid', $route->bindingFieldFor('post'));
    }

    public function testReadOnlySessionRoutesAreProperlySaved(): void
    {
        $this->routeCollection->add($this->newRoute('GET', 'entries', ['uses' => 'FooController@index', 'as' => 'entries'])->readOnlySession());
        $this->routeCollection->add($this->newRoute('GET', 'posts', ['uses' => 'FooController@index', 'as' => 'posts']));

        $routes = $this->collection();

        $this->assertTrue($routes->getByName('entries')->hasReadOnlySession());
        $this->assertFalse($routes->getByName('posts')->hasReadOnlySession());
    }

    public function testMatchingSlashedRoutes(): void
    {
        $this->routeCollection->add(
            $route = $this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $this->assertSame('foo', $this->collection()->match(Request::create('/foo/bar/'))->getName());
    }

    public function testMatchingUriWithQuery(): void
    {
        $this->routeCollection->add(
            $route = $this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $this->assertSame('foo', $this->collection()->match(Request::create('/foo/bar/?foo=bar'))->getName());
    }

    public function testMatchingRootUri(): void
    {
        $this->routeCollection->add(
            $route = $this->newRoute('GET', '/', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $this->assertSame('foo', $this->collection()->match(Request::create('http://example.com'))->getName());
    }

    public function testTrailingSlashIsTrimmedWhenMatchingCachedRoutes(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $request = Request::create('/foo/bar/');

        // Access to request path info before matching route
        $request->getPathInfo();

        $this->assertSame('foo', $this->collection()->match($request)->getName());
    }

    public function testMatchingRootUriWhenServedFromSubdirectory(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $request = Request::create('http://example.com/app/', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/app/index.php',
            'PHP_SELF' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
        ]);

        $this->assertSame('foo', $this->collection()->match($request)->getName());
    }

    public function testMatchingRootUriWithRepeatedSlashes(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', '/', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $this->assertSame('foo', $this->collection()->match(Request::create('http://example.com//'))->getName());

        $request = Request::create('http://example.com/app//', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/app/index.php',
            'PHP_SELF' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
        ]);

        $this->assertSame('foo', $this->collection()->match($request)->getName());
    }

    public function testMatchingUriWhenServedFromSubdirectory(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $request = Request::create('http://example.com/app/foo/bar/', 'GET', [], [], [], [
            'SCRIPT_NAME' => '/app/index.php',
            'PHP_SELF' => '/app/index.php',
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
        ]);

        $this->assertSame('foo', $this->collection()->match($request)->getName());
    }

    public function testTrailingSlashWithQueryStringIsTrimmedWhenMatchingCachedRoutes(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', 'foo/bar', ['uses' => 'FooController@index', 'as' => 'foo'])
        );

        $request = Request::create('/foo/bar/?foo=bar');

        // Access to request path info before matching route
        $request->getPathInfo();

        $this->assertSame('foo', $this->collection()->match($request)->getName());
    }

    public function testServerRequestsMatchWithoutTheirTrailingSlashButKeepIt(): void
    {
        $this->routeCollection->add(
            $this->newRoute('GET', 'users/{user}', ['uses' => 'FooController@index', 'as' => 'user'])
        );

        foreach (['compiled' => $this->collection(), 'plain' => $this->routeCollection] as $kind => $routes) {
            $swooleRequest = SwooleRequest::create();
            $swooleRequest->parse("GET /users/7/?tab=1 HTTP/1.1\r\nHost: example.com\r\n\r\n");
            $request = RequestBridge::createFromSwoole($swooleRequest);

            $route = $routes->match($request);

            $this->assertSame(['user', ['user' => '7']], [$route->getName(), $route->parameters()], $kind);
            // The request keeps the target it arrived with, as Laravel's does, for anything that reads it.
            $this->assertSame(['/users/7/?tab=1', '/users/7/'], [$request->getRequestUri(), $request->getPathInfo()], $kind);
        }
    }

    public function testRouteWithSamePathAndSameMethodButDiffDomainNameWithOptionsMethod(): void
    {
        $routes = [
            'foo_domain' => $this->newRoute('GET', 'same/path', [
                'uses' => 'FooController@index',
                'as' => 'foo',
                'domain' => 'foo.localhost',
            ]),
            'bar_domain' => $this->newRoute('GET', 'same/path', [
                'uses' => 'BarController@index',
                'as' => 'bar',
                'domain' => 'bar.localhost',
            ]),
            'no_domain' => $this->newRoute('GET', 'same/path', [
                'uses' => 'BarController@index',
                'as' => 'no_domain',
            ]),
        ];

        $this->routeCollection->add($routes['foo_domain']);
        $this->routeCollection->add($routes['bar_domain']);
        $this->routeCollection->add($routes['no_domain']);

        $expectedMethods = [
            'OPTIONS',
        ];

        $this->assertSame($expectedMethods, $this->collection()->match(
            Request::create('http://foo.localhost/same/path', 'OPTIONS')
        )->methods);

        $this->assertSame($expectedMethods, $this->collection()->match(
            Request::create('http://bar.localhost/same/path', 'OPTIONS')
        )->methods);

        $this->assertSame($expectedMethods, $this->collection()->match(
            Request::create('http://no.localhost/same/path', 'OPTIONS')
        )->methods);

        $this->assertEquals([
            'HEAD' => [
                'foo.localhostsame/path' => $routes['foo_domain'],
                'bar.localhostsame/path' => $routes['bar_domain'],
                'same/path' => $routes['no_domain'],
            ],
            'GET' => [
                'foo.localhostsame/path' => $routes['foo_domain'],
                'bar.localhostsame/path' => $routes['bar_domain'],
                'same/path' => $routes['no_domain'],
            ],
        ], $this->collection()->getRoutesByMethod());
    }

    /**
     * Create a new Route object.
     */
    protected function newRoute(array|string $methods, string $uri, mixed $action): Route
    {
        return (new Route($methods, $uri, $action))
            ->setRouter($this->router)
            ->setContainer($this->app);
    }

    /**
     * Create a new fallback Route object.
     */
    protected function fallbackRoute(mixed $action): Route
    {
        $placeholder = 'fallbackPlaceholder';

        return $this->newRoute(
            'GET',
            "{{$placeholder}}",
            $action
        )->where($placeholder, '.*')->fallback();
    }
}

class BindTrackingRouter extends Router
{
    public function newRoute(array|string $methods, string $uri, mixed $action): Route
    {
        return (new BindTrackingRoute($methods, $uri, $action))
            ->setRouter($this)
            ->setContainer($this->container);
    }
}

class BindTrackingRoute extends Route
{
    public int $bindCalls = 0;

    public function bind(Request $request): static
    {
        ++$this->bindCalls;

        return parent::bind($request);
    }
}

class StaticMatchTrackingRequest extends Request
{
    public int $hostReads = 0;

    public function getHost(): string
    {
        ++$this->hostReads;

        return parent::getHost();
    }
}
