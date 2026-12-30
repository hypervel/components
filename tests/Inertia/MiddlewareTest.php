<?php

declare(strict_types=1);

namespace Hypervel\Tests\Inertia;

use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response as BaseResponse;
use Hypervel\Inertia\AlwaysProp;
use Hypervel\Inertia\Inertia;
use Hypervel\Inertia\Middleware;
use Hypervel\Inertia\Response;
use Hypervel\Inertia\Ssr\HttpGateway;
use Hypervel\Inertia\Support\Header;
use Hypervel\Inertia\Testing\AssertableInertia;
use Hypervel\Routing\Route as RouteInstance;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Session;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Tests\Inertia\Fixtures\CustomUrlResolverMiddleware;
use Hypervel\Tests\Inertia\Fixtures\ExampleMiddleware;
use Hypervel\Tests\Inertia\Fixtures\PrecognitiveRequestMiddleware;
use Hypervel\Tests\Inertia\Fixtures\SsrExceptMiddleware;
use Hypervel\Tests\Inertia\Fixtures\StorePartialReloadsMiddleware;
use Hypervel\Tests\Inertia\Fixtures\WithAllErrorsMiddleware;
use Hypervel\Tests\Inertia\Fixtures\WithoutPreviousLocationMiddleware;
use LogicException;
use PHPUnit\Framework\Attributes\After;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function array_merge;
use function get_object_vars;
use function hash;
use function is_null;
use function json_encode;

class MiddlewareTest extends TestCase
{
    #[After]
    public function cleanupPublicFolder(): void
    {
        (new Filesystem)->cleanDirectory(public_path());
    }

    public function testNoResponseValueByDefaultMeansAutomaticallyRedirectingBackForInertiaRequests(): void
    {
        $fooCalled = false;
        Route::middleware(Middleware::class)->put('/', function () use (&$fooCalled) {
            $fooCalled = true;
        });

        $response = $this
            ->from('/foo')
            ->put('/', [], [
                'X-Inertia' => 'true',
                'Content-Type' => 'application/json',
            ]);

        $response->assertRedirect('/foo');
        $response->assertStatus(303);
        $response->assertHeader('Vary', 'X-Inertia');
        $this->assertTrue($fooCalled);
    }

    public function testRedirectsFromQueryRequestsAreConvertedTo303(): void
    {
        Route::middleware(Middleware::class)->match(['QUERY'], '/', function () {
            return redirect('/foo');
        });

        $response = $this->json('QUERY', '/', ['search' => 'foo'], [
            'X-Inertia' => 'true',
        ]);

        $response->assertRedirect('/foo');
        $response->assertStatus(303);
    }

    public function testNoResponseValueCanBeCustomizedByOverridingTheMiddlewareMethod(): void
    {
        Route::middleware(ExampleMiddleware::class)->get('/', function () {
            // Do nothing..
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('An empty Inertia response was returned.');

        $this
            ->withoutExceptionHandling()
            ->from('/foo')
            ->get('/', [
                'X-Inertia' => 'true',
                'Content-Type' => 'application/json',
            ]);
    }

    public function testNoResponseMeansNoResponseForNonInertiaRequests(): void
    {
        $fooCalled = false;
        Route::middleware(Middleware::class)->put('/', function () use (&$fooCalled) {
            $fooCalled = true;
        });

        $response = $this
            ->from('/foo')
            ->put('/', [], [
                'Content-Type' => 'application/json',
            ]);

        $response->assertNoContent(200);
        $response->assertHeader('Vary', 'X-Inertia');
        $this->assertTrue($fooCalled);
    }

    public function testInertiaVaryHeaderIsDeduplicatedCaseInsensitively(): void
    {
        $request = Request::create('/');
        $request->headers->set(Header::INERTIA, 'true');
        $response = new SymfonyResponse('content', 200, ['Vary' => 'x-inertia, Accept-Encoding']);

        $result = (new Middleware)->handle($request, fn () => $response);

        $this->assertSame($response, $result);
        $this->assertSame(['x-inertia', 'Accept-Encoding'], $result->getVary());
    }

    public function testAResponseBodyOfZeroIsNotTreatedAsEmptyForInertiaRequests(): void
    {
        $original = response('0');
        Route::middleware(Middleware::class)->get('/', fn () => $original);

        $response = $this->from('/foo')->get('/', ['X-Inertia' => 'true']);

        $response->assertOk();
        $this->assertSame($original, $response->baseResponse);
        $this->assertSame('0', $response->getContent());
    }

    public function testStreamedResponsesAreNotTreatedAsEmptyForInertiaRequests(): void
    {
        $original = response()->streamDownload(function (): void {
            echo 'hello';
        }, 'hello.txt');
        Route::middleware(Middleware::class)->get('/', fn () => $original);

        $response = $this->from('/foo')->get('/', ['X-Inertia' => 'true']);

        $response->assertOk();
        $response->assertDownload('hello.txt');
        $this->assertSame($original, $response->baseResponse);
        $this->assertFalse($response->baseResponse->getContent());
    }

    public function testFileDownloadsAreNotTreatedAsEmptyForInertiaRequests(): void
    {
        $original = response()->download(__DIR__ . '/Fixtures/ExamplePage.vue', 'example.vue');
        Route::middleware(Middleware::class)->get('/', fn () => $original);

        $response = $this->from('/foo')->get('/', ['X-Inertia' => 'true']);

        $response->assertOk();
        $response->assertDownload('example.vue');
        $this->assertSame($original, $response->baseResponse);
        $this->assertFalse($response->baseResponse->getContent());
    }

    public function testTheVersionIsOptional(): void
    {
        $this->prepareMockEndpoint();

        $response = $this->get('/', [
            'X-Inertia' => 'true',
        ]);

        $response->assertSuccessful();
        $response->assertHeader('Vary', 'X-Inertia');
        $response->assertJson(['component' => 'User/Edit']);
    }

    public function testTheVersionCanBeANumber(): void
    {
        $this->prepareMockEndpoint($version = 1597347897973);

        $response = $this->get('/', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
        ]);

        $response->assertSuccessful();
        $response->assertJson(['component' => 'User/Edit']);
    }

    public function testTheVersionCanBeAString(): void
    {
        $this->prepareMockEndpoint($version = 'foo-version');

        $response = $this->get('/', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
        ]);

        $response->assertSuccessful();
        $response->assertJson(['component' => 'User/Edit']);
    }

    public function testItWillInstructInertiaToReloadOnAVersionMismatch(): void
    {
        $this->prepareMockEndpoint('1234');

        $response = $this->get('/', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => '4321',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Location', $this->baseUrl);
        $response->assertHeader('X-Inertia-Version', '1234');
        $response->assertHeader('Vary', 'X-Inertia');
        self::assertEmpty($response->getContent());
    }

    public function testTheUrlCanBeResolvedWithACustomResolver(): void
    {
        $this->prepareMockEndpoint(middleware: new CustomUrlResolverMiddleware);

        $response = $this->withoutExceptionHandling()->get('/', [
            'X-Inertia' => 'true',
        ]);

        $response->assertSuccessful();
        $response->assertJson([
            'component' => 'User/Edit',
            'url' => '/my-custom-url',
        ]);
    }

    public function testValidationErrorsAreRegisteredAsOfDefault(): void
    {
        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $this->assertInstanceOf(AlwaysProp::class, Inertia::getShared('errors'));
        });

        $this->withoutExceptionHandling()->get('/');
    }

    public function testValidationErrorsCanBeEmpty(): void
    {
        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertEmpty(get_object_vars($errors));
        });

        $this->withoutExceptionHandling()->get('/');
    }

    public function testValidationErrorsAreMappedToStringsByDefault(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('default', new MessageBag([
            'name' => ['The name field is required.'],
            'email' => ['Not a valid email address.', 'Another email error.'],
        ])));

        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertSame('The name field is required.', $errors->name);
            $this->assertSame('Not a valid email address.', $errors->email);
        });

        $this->withoutExceptionHandling()->get('/');
    }

    public function testValidationErrorsWithKeyedMessagesAreMappedToFirstMessage(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('default', new MessageBag([
            'email' => ['taken' => 'Email taken.', 'invalid' => 'Not a valid email address.'],
        ])));

        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertSame('Email taken.', $errors->email);
        });

        $this->withoutExceptionHandling()->get('/');
    }

    public function testValidationErrorsCanRemainMultiplePerField(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('default', new MessageBag([
            'name' => ['The name field is required.'],
            'email' => ['Not a valid email address.', 'Another email error.'],
        ])));

        Route::middleware([StartSession::class, WithAllErrorsMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertSame(['The name field is required.'], $errors->name);
            $this->assertSame(
                ['Not a valid email address.', 'Another email error.'],
                $errors->email
            );
        });

        $this->withoutExceptionHandling()->get('/');
    }

    public function testValidationErrorsWithNamedErrorBagsAreScoped(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('example', new MessageBag([
            'name' => 'The name field is required.',
            'email' => 'Not a valid email address.',
        ])));

        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertSame('The name field is required.', $errors->example->name);
            $this->assertSame('Not a valid email address.', $errors->example->email);
        });

        $this->withoutExceptionHandling()->get('/');
    }

    public function testDefaultValidationErrorsCanBeOverwritten(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('example', new MessageBag([
            'name' => 'The name field is required.',
            'email' => 'Not a valid email address.',
        ])));

        $this->prepareMockEndpoint(null, ['errors' => 'foo']);
        $response = $this->get('/', ['X-Inertia' => 'true']);

        $response->assertJson([
            'props' => [
                'errors' => 'foo',
            ],
        ]);
    }

    public function testValidationErrorsAreScopedToErrorBagHeader(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('default', new MessageBag([
            'name' => 'The name field is required.',
            'email' => 'Not a valid email address.',
        ])));

        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertSame('The name field is required.', $errors->example->name);
            $this->assertSame('Not a valid email address.', $errors->example->email);
        });

        $this->withoutExceptionHandling()->get('/', ['X-Inertia-Error-Bag' => 'example']);
    }

    public function testValidationErrorsPreserveAZeroErrorBagHeader(): void
    {
        Session::put('errors', (new ViewErrorBag)->put('default', new MessageBag([
            'name' => 'The name field is required.',
        ])));

        Route::middleware([StartSession::class, ExampleMiddleware::class])->get('/', function () {
            $errors = Inertia::getShared('errors')();

            $this->assertIsObject($errors);
            $this->assertSame('The name field is required.', $errors->{'0'}->name);
        });

        $this->withoutExceptionHandling()->get('/', ['X-Inertia-Error-Bag' => '0']);
    }

    public function testMiddlewareCanChangeTheRootViewViaAProperty(): void
    {
        $this->prepareMockEndpoint(null, [], new class extends Middleware {
            protected string $rootView = 'welcome';
        });

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewIs('welcome');
    }

    public function testMiddlewareCanChangeTheRootViewByOverridingTheRootviewMethod(): void
    {
        $this->prepareMockEndpoint(null, [], new class extends Middleware {
            public function rootView(Request $request): string
            {
                return 'welcome';
            }
        });

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewIs('welcome');
    }

    public function testDetermineTheVersionByAHashOfTheAssetUrl(): void
    {
        config(['app.asset_url' => $url = 'https://example.com/assets']);

        $this->prepareMockEndpoint(middleware: new Middleware);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewHas('page.version', hash('xxh128', $url));
    }

    public function testDetermineTheVersionByAHashOfTheViteManifest(): void
    {
        $filesystem = new Filesystem;
        $filesystem->ensureDirectoryExists(public_path('build'));
        $filesystem->put(
            public_path('build/manifest.json'),
            $contents = json_encode(['vite' => true])
        );

        $this->prepareMockEndpoint(middleware: new Middleware);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewHas('page.version', hash('xxh128', $contents));
    }

    public function testDetermineTheVersionByAHashOfTheMixManifest(): void
    {
        $filesystem = new Filesystem;
        $filesystem->ensureDirectoryExists(public_path());
        $filesystem->put(
            public_path('mix-manifest.json'),
            $contents = json_encode(['mix' => true])
        );

        $this->prepareMockEndpoint(middleware: new Middleware);

        $response = $this->get('/');
        $response->assertOk();
        $response->assertViewHas('page.version', hash('xxh128', $contents));
    }

    public function testMiddlewareShareOnce(): void
    {
        $middleware = new class extends Middleware {
            public function shareOnce(Request $request): array
            {
                return [
                    'permissions' => fn () => ['admin' => true],
                    'settings' => Inertia::once(fn () => ['theme' => 'dark'])
                        ->as('app-settings')
                        ->until(60),
                ];
            }
        };

        Route::middleware(StartSession::class)->get('/', function (Request $request) use ($middleware) {
            return $middleware->handle($request, function ($request) {
                return Inertia::render('User/Edit')->toResponse($request);
            });
        });

        $response = $this->get('/', ['X-Inertia' => 'true']);

        $response->assertSuccessful();
        $response->assertJson([
            'props' => [
                'permissions' => ['admin' => true],
                'settings' => ['theme' => 'dark'],
            ],
            'onceProps' => [
                'permissions' => ['prop' => 'permissions', 'expiresAt' => null],
                'app-settings' => ['prop' => 'settings'],
            ],
        ]);
        $this->assertNotNull($response->json('onceProps.app-settings.expiresAt'));
    }

    public function testMiddlewareShareAndShareOnceAreMerged(): void
    {
        $middleware = new class extends Middleware {
            public function share(Request $request): array
            {
                return array_merge(parent::share($request), [
                    'flash' => fn () => ['message' => 'Hello'],
                ]);
            }

            public function shareOnce(Request $request): array
            {
                return array_merge(parent::shareOnce($request), [
                    'permissions' => fn () => ['admin' => true],
                ]);
            }
        };

        Route::middleware(StartSession::class)->get('/', function (Request $request) use ($middleware) {
            return $middleware->handle($request, function ($request) {
                return Inertia::render('User/Edit')->toResponse($request);
            });
        });

        $response = $this->get('/', ['X-Inertia' => 'true']);

        $response->assertSuccessful();
        $response->assertJson([
            'props' => [
                'flash' => ['message' => 'Hello'],
                'permissions' => ['admin' => true],
            ],
            'onceProps' => [
                'permissions' => ['prop' => 'permissions', 'expiresAt' => null],
            ],
        ]);
    }

    public function testFlashDataIsPreservedOnNonInertiaRedirect(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->get('/action', function () {
            Inertia::flash('message', 'Success!');

            return redirect('/dashboard');
        });

        Route::middleware([StartSession::class, Middleware::class])->get('/dashboard', function () {
            return Inertia::render('Dashboard');
        });

        $response = $this->get('/action');
        $response->assertRedirect('/dashboard');

        $response = $this->get('/dashboard', ['X-Inertia' => 'true']);
        $response->assertJson([
            'flash' => ['message' => 'Success!'],
        ]);
    }

    public function testFlashDataIsPreservedWhenTheAssetVersionChanged(): void
    {
        config()->set('app.asset_url', 'https://cdn.example.com');

        $this->prepareFlashEndpoints();

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'outdated'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', $this->baseUrl . '/posts');

        $this->get('/posts')->assertInertia(fn (AssertableInertia $page) => $page->hasFlash('message', 'Saved!'));
    }

    public function testFlashDataIsIncludedWhenACustomVersionChangeHandlerReturnsThePage(): void
    {
        config()->set('app.asset_url', 'https://cdn.example.com');

        $this->app->instance(Middleware::class, new class extends Middleware {
            public function onVersionChange(Request $request, SymfonyResponse $response): SymfonyResponse
            {
                return $response;
            }
        });

        $this->prepareFlashEndpoints();

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'outdated'])
            ->assertOk()
            ->assertJson(['flash' => ['message' => 'Saved!']]);
    }

    public function testFlashDataOfMultipleRendersIsPreservedWhenTheAssetVersionChanged(): void
    {
        config()->set('app.asset_url', 'https://cdn.example.com');

        $this->prepareFlashEndpoints();

        Route::middleware([StartSession::class, Middleware::class])->get('/posts/rendered-twice', function (Request $request) {
            Inertia::render('Posts')->toResponse($request);

            Inertia::flash('status', 'Reordered!')->flash('42', 'Invoice');

            return Inertia::render('Posts');
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts/rendered-twice', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'outdated'])->assertStatus(409);

        $this->get('/posts')->assertInertia(
            fn (AssertableInertia $page) => $page
                ->hasFlash('message', 'Saved!')
                ->hasFlash('status', 'Reordered!')
                ->hasFlash('42', 'Invoice')
        );
    }

    public function testExplicitlyPulledFlashDataIsNotRestoredWhenTheAssetVersionChanged(): void
    {
        config()->set('app.asset_url', 'https://cdn.example.com');

        $this->prepareFlashEndpoints();

        Route::middleware([StartSession::class, Middleware::class])->get('/posts/pulled', function () {
            Inertia::pullFlashed();

            return Inertia::render('Posts');
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts/pulled', ['X-Inertia' => 'true', 'X-Inertia-Version' => 'outdated'])->assertStatus(409);

        $this->get('/posts')->assertInertia(fn (AssertableInertia $page) => $page->missingFlash('message'));
    }

    public function testFlashDataIsPreservedWhenAnEmptyResponseRedirectsBack(): void
    {
        $this->prepareFlashEndpoints();

        Route::middleware([StartSession::class, Middleware::class])->put('/posts/order', function () {
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->from('/posts')->put('/posts/order', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts', ['X-Inertia' => 'true'])->assertJson([
            'flash' => ['message' => 'Saved!'],
        ]);
    }

    public function testFlashDataIsPreservedWhenAnEmptyResponseReturnsALocationResponse(): void
    {
        $this->app->instance(Middleware::class, new class extends Middleware {
            public function onEmptyResponse(Request $request, SymfonyResponse $response): SymfonyResponse
            {
                return Inertia::location('/posts');
            }
        });

        $this->prepareFlashEndpoints();

        Route::middleware([StartSession::class, Middleware::class])->put('/posts/order', function () {
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->put('/posts/order', [], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', '/posts');

        $this->get('/posts')->assertInertia(fn (AssertableInertia $page) => $page->hasFlash('message', 'Saved!'));
    }

    public function testEmptyResponseRedirectingWithHashFragmentReturns409ForInertiaRequests(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->put('/posts/order', function () {
        });

        $response = $this->from('/article#section')->put('/posts/order', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Redirect', $this->baseUrl . '/article#section');
    }

    public function testFlashDataIsPreservedOnLocationResponse(): void
    {
        $this->prepareFlashEndpoints();

        Route::middleware([StartSession::class, Middleware::class])->get('/posts/reload', function () {
            return Inertia::location('/posts');
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts/reload', ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', '/posts');

        $this->get('/posts')->assertInertia(fn (AssertableInertia $page) => $page->hasFlash('message', 'Saved!'));
    }

    public function testCreatedLocationWithFragmentDoesNotRedirectOrReflash(): void
    {
        $this->prepareFlashEndpoints();
        Route::middleware([StartSession::class, Middleware::class])->post('/posts/create', function () {
            return response('', 201, ['Location' => '/posts/1#comments']);
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');
        $this->post('/posts/create', [], ['X-Inertia' => 'true'])->assertCreated()->assertLocation('/posts/1#comments');
        $this->get('/posts')->assertInertia(fn (AssertableInertia $page) => $page->missingFlash('message'));
    }

    public function testFlashDataIsNotPreservedWhenASuccessfulResponseHasALocationHeader(): void
    {
        $this->prepareFlashEndpoints();

        Route::middleware([StartSession::class, Middleware::class])->get('/posts/export', function () {
            return response('posts.csv')->header('X-Inertia-Location', '/posts');
        });

        $this->post('/posts', [], ['X-Inertia' => 'true'])->assertRedirect('/posts');

        $this->get('/posts/export', ['X-Inertia' => 'true'])->assertOk();

        $this->get('/posts')->assertInertia(fn (AssertableInertia $page) => $page->missingFlash('message'));
    }

    public function testInertiaVisitsAreStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users?filter=active', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/users?filter=active', 'users.index');
    }

    public function testInertiaVisitsAreNotStoredAsThePreviousUrlAndRouteByDefault(): void
    {
        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/initial', 'initial');
    }

    public function testEmptyInertiaVisitsRedirectToThePreviousLocationWithoutAReferrer(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        Route::middleware([StartSession::class, Middleware::class])
            ->get('/empty', fn (): BaseResponse => response(''));

        $this->get('/initial')->assertOk();

        $this->get('/empty', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertRedirect('/initial');
    }

    public function testInertiaPrefetchVisitsAreNotStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'Purpose' => 'prefetch',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/initial', 'initial');
    }

    public function testNonInertiaAjaxRequestsAreNotStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/initial', 'initial');
    }

    public function testNonGetInertiaRequestsAreNotStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->post('/users', [], [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/initial', 'initial');
    }

    public function testPrecognitiveInertiaRequestsAreNotStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'Precognition' => 'true',
        ])->assertSuccessful();

        $this->assertPreviousLocation($this->baseUrl . '/initial', 'initial');
    }

    public function testPartialReloadsAreNotStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->get('/users?page=2', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Partial-Component' => 'Users/Index',
            'X-Inertia-Partial-Data' => 'users',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/users', 'users.index');
    }

    public function testPartialVisitsToAnotherComponentAreStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints();

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Data' => 'users',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/users', 'users.index');
    }

    public function testPartialReloadsCanBeStoredAsThePreviousUrlAndRoute(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints(StorePartialReloadsMiddleware::class);

        $this->get('/initial')->assertOk();

        $this->get('/users?page=2', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Partial-Component' => 'Users/Index',
            'X-Inertia-Partial-Data' => 'users',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/users?page=2', 'users.index');
    }

    public function testStoringThePreviousUrlAndRouteCanBeDisabled(): void
    {
        config()->set('inertia.store_previous_url', true);

        $this->preparePreviousLocationEndpoints(WithoutPreviousLocationMiddleware::class);

        $this->get('/initial')->assertOk();

        $this->get('/users', [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ])->assertOk();

        $this->assertPreviousLocation($this->baseUrl . '/initial', 'initial');
    }

    public function testRedirectWithHashFragmentReturns409ForInertiaRequests(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->get('/action', function () {
            return redirect('/article#section');
        });

        $response = $this->get('/action', [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Redirect', $this->baseUrl . '/article#section');
        $response->assertHeader('Vary', 'X-Inertia');
        self::assertEmpty($response->getContent());
    }

    public function testRedirectWithoutHashFragmentIsNotIntercepted(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->post('/action', function () {
            return redirect('/article');
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertRedirect('/article');
        $response->assertStatus(302);
    }

    public function testRedirectWithHashFragmentIsNotInterceptedForNonInertiaRequests(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->get('/action', function () {
            return redirect('/article#section');
        });

        $response = $this->get('/action');

        $response->assertRedirect($this->baseUrl . '/article#section');
        $response->assertStatus(302);
    }

    public function testPostRedirectWithHashFragmentReturns409ForInertiaRequests(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->post('/action', function () {
            return redirect('/article#section');
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Redirect', $this->baseUrl . '/article#section');
    }

    public function testRedirectWithHashFragmentIsNotInterceptedForPrefetchRequests(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->get('/action', function () {
            return redirect('/article#section');
        });

        $response = $this->get('/action', [
            'X-Inertia' => 'true',
            'Purpose' => 'prefetch',
        ]);

        $response->assertRedirect($this->baseUrl . '/article#section');
    }

    public function testDeferredCallbacksRunWhenAFragmentRedirectIsReturned(): void
    {
        $called = false;

        Route::middleware([StartSession::class, Middleware::class])->post('/action', function () use (&$called): RedirectResponse {
            defer(function () use (&$called): void {
                $called = true;
            });

            return redirect('/article#section');
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Redirect', $this->baseUrl . '/article#section');
        $this->assertTrue($called);
    }

    public function testDeferredCallbacksRunWhenALocationVisitIsReturned(): void
    {
        $called = false;

        Route::middleware([StartSession::class, Middleware::class])->post('/action', function () use (&$called): SymfonyResponse {
            defer(function () use (&$called): void {
                $called = true;
            });

            return Inertia::location('https://inertiajs.com');
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Location', 'https://inertiajs.com');
        $this->assertTrue($called);
    }

    public function testDeferredCallbacksRunWhenTheMiddlewareIsRegisteredGlobally(): void
    {
        $called = false;

        $kernel = $this->app->make(HttpKernelContract::class);
        $kernel->pushMiddleware(Middleware::class);

        Route::middleware(StartSession::class)->post('/action', function () use (&$called): RedirectResponse {
            defer(function () use (&$called): void {
                $called = true;
            });

            return redirect('/article#section');
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(409);
        $this->assertTrue($called);
    }

    public function testDeferredCallbacksAreSkippedWhenAControlHeaderIsSetOnAFailedResponse(): void
    {
        $called = false;

        Route::middleware([StartSession::class, Middleware::class])->post('/action', function () use (&$called): BaseResponse {
            defer(function () use (&$called): void {
                $called = true;
            });

            return response('', 500, ['X-Inertia-Redirect' => '/article#section']);
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(500);
        $this->assertFalse($called);
    }

    public function testDeferredCallbacksAreSkippedOnAVersionMismatchReload(): void
    {
        $called = false;

        $middleware = new ExampleMiddleware('1234');

        Route::middleware(StartSession::class)->get('/', function (Request $request) use ($middleware, &$called): SymfonyResponse {
            return $middleware->handle($request, function (Request $request) use (&$called): SymfonyResponse {
                defer(function () use (&$called): void {
                    $called = true;
                });

                return Inertia::render('User/Edit')->toResponse($request);
            });
        });

        $response = $this->get('/', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => '4321',
        ]);

        $response->assertStatus(409);
        $response->assertHeader('X-Inertia-Location', $this->baseUrl);
        $this->assertFalse($called);
    }

    public function testDeferredCallbacksAreSkippedOnAFailedResponse(): void
    {
        $called = false;

        Route::middleware([StartSession::class, Middleware::class])->post('/action', function () use (&$called): never {
            defer(function () use (&$called): void {
                $called = true;
            });

            abort(500);
        });

        $response = $this->post('/action', [], [
            'X-Inertia' => 'true',
        ]);

        $response->assertStatus(500);
        $this->assertFalse($called);
    }

    public function testTheVaryHeaderIsSet(): void
    {
        Route::middleware(Middleware::class)->get('/', function () {
            return Inertia::render('User/Edit');
        });

        $response = $this->get('/');

        $this->assertSame(['X-Inertia'], $response->headers->all('Vary'));
    }

    public function testExistingVaryHeaderValuesArePreserved(): void
    {
        $original = null;
        Route::middleware(Middleware::class)->get('/', function (Request $request) use (&$original) {
            return $original = Inertia::render('User/Edit')->toResponse($request)->setVary('Accept-Language');
        });

        $response = $this->get('/');

        $this->assertSame($original, $response->baseResponse);
        $this->assertSame(['Accept-Language, X-Inertia'], $response->headers->all('Vary'));
    }

    public function testTheVaryHeaderIsNotDuplicated(): void
    {
        Route::middleware(Middleware::class)->get('/', function (Request $request) {
            return Inertia::render('User/Edit')->toResponse($request)->setVary('X-Inertia');
        });

        $response = $this->get('/');

        $this->assertSame(['X-Inertia'], $response->headers->all('Vary'));
    }

    public function testEmptyVaryHeaderValuesAreDiscarded(): void
    {
        Route::middleware(Middleware::class)->get('/', function (Request $request) {
            return Inertia::render('User/Edit')->toResponse($request)->setVary('');
        });

        $response = $this->get('/');

        $this->assertSame(['X-Inertia'], $response->headers->all('Vary'));
    }

    public function testExistingVaryHeaderValuesArePreservedOnPrecognitiveRoutes(): void
    {
        Route::middleware([HandlePrecognitiveRequests::class, Middleware::class])->get('/', function (Request $request) {
            return Inertia::render('User/Edit')->toResponse($request)->setVary('Accept-Language');
        });

        $response = $this->get('/');

        $this->assertSame(['Accept-Language, X-Inertia, Precognition'], $response->headers->all('Vary'));
    }

    public function testMiddlewareRegistersSsrExceptPaths(): void
    {
        $middleware = new SsrExceptMiddleware;

        Route::middleware(StartSession::class)->get('/admin/dashboard', function (Request $request) use ($middleware) {
            return $middleware->handle($request, function ($request) {
                $this->assertContains('admin/*', app(HttpGateway::class)->getExcludedPaths());
                $this->assertContains('nova/*', app(HttpGateway::class)->getExcludedPaths());

                return Inertia::render('Admin/Dashboard')->toResponse($request);
            });
        });

        $response = $this->withoutExceptionHandling()->get('/admin/dashboard');

        $response->assertSuccessful();
    }

    public function testVersionIsCachedForWorkerLifetime(): void
    {
        $filesystem = new Filesystem;
        $filesystem->ensureDirectoryExists(public_path('build'));
        $filesystem->put(
            public_path('build/manifest.json'),
            $originalContents = json_encode(['v1' => true])
        );

        $middleware = new Middleware;
        $request = Request::create('/');

        $firstVersion = $middleware->version($request);
        $this->assertSame(hash('xxh128', $originalContents), $firstVersion);

        // Change the manifest — cached version should still be returned
        $filesystem->put(
            public_path('build/manifest.json'),
            json_encode(['v2' => true])
        );

        $secondVersion = $middleware->version($request);
        $this->assertSame($firstVersion, $secondVersion);
    }

    public function testVersionCacheResetsAfterFlushState(): void
    {
        $filesystem = new Filesystem;
        $filesystem->ensureDirectoryExists(public_path('build'));
        $filesystem->put(
            public_path('build/manifest.json'),
            json_encode(['v1' => true])
        );

        $middleware = new Middleware;
        $request = Request::create('/');

        $firstVersion = $middleware->version($request);

        Middleware::flushState();

        $filesystem->put(
            public_path('build/manifest.json'),
            $newContents = json_encode(['v2' => true])
        );

        $secondVersion = $middleware->version($request);
        $this->assertSame(hash('xxh128', $newContents), $secondVersion);
        $this->assertNotSame($firstVersion, $secondVersion);
    }

    /**
     * Register an Inertia endpoint handled by the given or an example middleware.
     *
     * @param array<string, mixed> $shared
     */
    private function prepareMockEndpoint(int|string|null $version = null, array $shared = [], ?Middleware $middleware = null): RouteInstance
    {
        if (is_null($middleware)) {
            $middleware = new ExampleMiddleware($version, $shared);
        }

        return Route::middleware(StartSession::class)->get('/', function (Request $request) use ($middleware) {
            return $middleware->handle($request, function ($request) {
                return Inertia::render('User/Edit', ['user' => ['name' => 'Jonathan']])->toResponse($request);
            });
        });
    }

    /**
     * Assert the previous URL and route stored in the session.
     */
    private function assertPreviousLocation(string $url, string $route): void
    {
        $response = $this->post('/inspect-previous');

        $response->assertJsonPath('url', $url);
        $response->assertJsonPath('route', $route);
    }

    /**
     * Register the routes used by the previous location tests.
     *
     * @param class-string<Middleware> $middleware
     */
    private function preparePreviousLocationEndpoints(string $middleware = Middleware::class): void
    {
        Route::middleware([StartSession::class, $middleware])->get('/initial', function (): BaseResponse {
            return response('Initial page');
        })->name('initial');

        Route::middleware([
            StartSession::class,
            PrecognitiveRequestMiddleware::class,
            $middleware,
        ])->match(['GET', 'POST'], '/users', function (): Response {
            return Inertia::render('Users/Index');
        })->name('users.index');

        Route::middleware(StartSession::class)->post('/inspect-previous', function (Request $request): JsonResponse {
            return response()->json([
                'url' => $request->session()->previousUrl(),
                'route' => $request->session()->previousRoute(),
            ]);
        });
    }

    /**
     * Register the routes used by the flash preservation tests.
     */
    private function prepareFlashEndpoints(): void
    {
        Route::middleware([StartSession::class, Middleware::class])->post('/posts', function () {
            Inertia::flash('message', 'Saved!');

            return redirect('/posts');
        });

        Route::middleware([StartSession::class, Middleware::class])->get('/posts', function () {
            return Inertia::render('Posts');
        });
    }
}
