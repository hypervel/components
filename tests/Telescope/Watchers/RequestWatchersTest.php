<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response as HttpResponse;
use Hypervel\Http\UploadedFile;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Routing\Controllers\HasMiddleware;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Response;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Facades\View;
use Hypervel\Support\Json;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\RequestWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function array_fill;
use function parse_str;
use function parse_url;
use function str_repeat;
use function str_replace;

#[WithConfig('telescope.watchers', [
    RequestWatcher::class => true,
])]
class RequestWatchersTest extends FeatureTestCase
{
    public function testRequestWatcherRegistersRequests(): void
    {
        CarbonImmutable::setTestNow('2026-08-06 12:00:00 UTC');

        $result = ['email' => 'john@example.com'];
        Route::get('/emails', fn () => $result);

        $this->call('GET', '/emails', server: [
            'REQUEST_TIME_FLOAT' => CarbonImmutable::now()->subSeconds(5)->getPreciseTimestamp(6) / 1_000_000,
        ])->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame(200, $entry->content['response_status']);
        $this->assertSame('/emails', $entry->content['uri']);
        $this->assertSame($result, $entry->content['response']);
        $this->assertSame(5000, $entry->content['duration']);
    }

    public function testRequestWatcherRecordsClosureMiddleware(): void
    {
        Route::get('/closure-middleware', ClosureMiddlewareController::class)->middleware(StartSession::class);

        $this->get('/closure-middleware')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame([StartSession::class, 'Closure'], $entry->content['middleware']);
    }

    public function testRequestWatcherRecordsResponseAtTheEntryContentChildLimit(): void
    {
        $response = $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH - 1);
        Route::get('/deep-response', fn () => response()->json($response));

        $this->get('/deep-response')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame($response, $entry->content['response']);
    }

    public function testRequestWatcherPurgesResponseOverTheEntryContentChildLimitWithoutMediaTypeGate(): void
    {
        $response = $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH);
        Route::get('/deep-response', fn () => Response::make(
            Json::encode($response),
            headers: ['Content-Type' => 'text/html'],
        ));

        $this->get('/deep-response')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(Telescope::PURGED_VALUE, $entry->content['response']);
    }

    public function testRequestWatcherRegisters404(): void
    {
        $this->get('/whatever');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame(404, $entry->content['response_status']);
        $this->assertSame('/whatever', $entry->content['uri']);
    }

    public function testRequestWatcherHidesPassword(): void
    {
        Route::post('/auth', fn () => 'success');

        $this->post('/auth', [
            'email' => 'telescope@hypervel.org',
            'password' => 'secret',
            'password_confirmation' => 'secret',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('telescope@hypervel.org', $entry->content['payload']['email']);
        $this->assertSame('REDACTED', $entry->content['payload']['password']);
        $this->assertSame('REDACTED', $entry->content['payload']['password_confirmation']);
    }

    public function testRequestWatcherHidesAuthorization(): void
    {
        Route::post('/dashboard', fn () => 'success');

        $this->post('/dashboard', [], [
            'authorization' => 'Basic YWxhZGRpbjpvcGVuc2VzYW1l',
            'content-type' => 'application/json',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('application/json', $entry->content['headers']['content-type']);
        $this->assertSame('REDACTED', $entry->content['headers']['authorization']);
    }

    public function testRequestWatcherHidesPhpAuthPw(): void
    {
        Route::post('/dashboard', fn () => 'success');

        $this->post('/dashboard', [], [
            'php-auth-pw' => 'secret',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('REDACTED', $entry->content['headers']['php-auth-pw']);
    }

    public function testSignedRequestCredentialsAreHiddenInTheUriAndPayload(): void
    {
        Route::get('/signed-download', fn () => 'file')->name('signed-download')->middleware(['web', 'signed']);
        $url = URL::temporarySignedRoute('signed-download', now()->addMinutes(5));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->withHeader('Referer', $url)->get($url)->assertSuccessful()->assertSessionHas('_previous.url', $url);

        $entry = $this->loadTelescopeEntries()->first();
        $maskedUrl = str_replace($query['signature'], 'REDACTED', $url);
        $this->assertSame('/signed-download?expires=' . $query['expires'] . '&signature=REDACTED', $entry->content['uri']);
        $this->assertSame(['expires' => $query['expires'], 'signature' => 'REDACTED'], $entry->content['payload']);
        $this->assertSame($maskedUrl, $entry->content['headers']['referer']);
        $this->assertSame($maskedUrl, $entry->content['session']['_previous']['url']);
    }

    public function testOneTimeLinksAreMaskedAcrossRequestSessionContextAndViewData(): void
    {
        View::addNamespace('tests', __DIR__ . '/../Fixtures/views');
        $url = '/reset?token=private-value&code=private-value';
        Route::get('/reset', function (Request $request) use ($url) {
            $request->session()->put('form', ['current_password' => 'private-value', 'code_verifier' => 'private-value']);
            ContextRepository::getInstance()->add('form', ['password' => 'private-value', 'code' => 403]);
            ContextRepository::getInstance()->addHidden('token', 'private-value');

            return View::make('tests::fake-view', [
                'items' => [],
                'page' => ['url' => $url, 'props' => ['token' => $request->query('token')]],
            ]);
        })->middleware('web');

        $this->withHeaders(['Referer' => $url, 'X-XSRF-Token' => 'private-value'])
            ->get($url)
            ->assertViewHas('page', ['url' => $url, 'props' => ['token' => 'private-value']])
            ->assertSessionHas('form.current_password', 'private-value');

        $content = $this->loadTelescopeEntries()->sole()->content;
        $this->assertSame(403, $content['context']['data']['form']['code']);
        $this->assertSame('/reset?token=REDACTED&code=REDACTED', $content['response']['data']['page']['url']);
        $this->assertSame('REDACTED', $content['session']['_token']);
        $this->assertArrayNotHasKey('hidden', $content['context']);
        $this->assertStringNotContainsString('private-value', Json::encode($content));
    }

    public function testNoStoreResponseBodyIsOmitted(): void
    {
        Route::get('/codes', fn () => response()->json(['private'])->header('Cache-Control', 'no-store'));

        $this->get('/codes')->assertExactJson(['private']);

        $this->assertSame(Telescope::PURGED_VALUE, $this->loadTelescopeEntries()->sole()->content['response']);
    }

    public function testOversizedPlainTextInputIsPurged(): void
    {
        Route::post('/plain', fn () => 'ok');
        $this->call('POST', '/plain', server: ['CONTENT_TYPE' => 'text/plain'], content: str_repeat('a', 65537))
            ->assertSuccessful();

        $this->assertSame(Telescope::PURGED_VALUE, $this->loadTelescopeEntries()->sole()->content['payload']);
    }

    public function testIntendedSignedUrlIsHiddenInTheRecordedSession(): void
    {
        Route::get('/login', fn () => 'Login')->name('login')->middleware('web');
        Route::get('/protected', fn () => 'Private')->name('protected')->middleware(['web', 'auth', 'signed']);
        $url = URL::signedRoute('protected');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->get($url)->assertRedirect(route('login'))->assertSessionHas('url.intended', $url);

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertSame(str_replace($query['signature'], 'REDACTED', $url), $entry->content['session']['url']['intended']);
    }

    public function testRedirectCredentialsAreHiddenInTheRecordedTargetAndHeader(): void
    {
        $url = 'https://bucket.s3.amazonaws.com/private.txt?X-Amz-Signature=signature&X-Amz-Security-Token=session&X-Amz-Expires=300';
        Route::get('/download', fn () => redirect($url));

        $this->get('/download')->assertRedirect($url);

        $entry = $this->loadTelescopeEntries()->first();
        $masked = 'https://bucket.s3.amazonaws.com/private.txt?X-Amz-Signature=REDACTED&X-Amz-Security-Token=REDACTED&X-Amz-Expires=300';
        $this->assertSame('Redirected to ' . $masked, $entry->content['response']);
        $this->assertSame($masked, $entry->content['response_headers']['location']);
    }

    #[WithConfig('app.sensitive_fields', ['en'])]
    public function testDottedNamesMaskLiteralAndNestedFieldsWithoutCreatingMissingPaths(): void
    {
        Route::get('/titles', static fn () => response()->json([
            'title.en' => 'A',
            'title' => ['en' => 'B', 'fr' => 'C'],
            'summary.en' => 'D',
            'author' => ['name.first' => 'E'],
        ]));

        $this->get('/titles');

        $this->assertSame([
            'title.en' => 'REDACTED',
            'title' => ['en' => 'REDACTED', 'fr' => 'C'],
            'summary.en' => 'REDACTED',
            'author' => ['name.first' => 'E'],
        ], $this->loadTelescopeEntries()->first()->content['response']);
    }

    #[WithConfig('app.sensitive_fields', ['X-Zero', 'zero', 'false', 'empty', 'null'])]
    public function testRequestWatcherHidesNestedFalseySecrets(): void
    {
        Route::post('/falsey-secrets', function (Request $request) {
            $request->session()->put('profile', [
                'zero' => 0,
                'false' => false,
                'empty' => '',
                'null' => null,
            ]);

            return response()->json(['profile' => [
                'zero' => 0,
                'false' => false,
                'empty' => '',
                'null' => null,
            ]]);
        })->middleware(StartSession::class);

        $this->post('/falsey-secrets', [
            'profile' => [
                'zero' => 0,
                'false' => false,
                'empty' => '',
                'null' => null,
            ],
        ], ['x-zero' => '0']);

        $entry = $this->loadTelescopeEntries()->first();
        $masked = [
            'zero' => 'REDACTED',
            'false' => 'REDACTED',
            'empty' => 'REDACTED',
            'null' => 'REDACTED',
        ];

        $this->assertSame('REDACTED', $entry->content['headers']['x-zero']);
        $this->assertSame($masked, $entry->content['payload']['profile']);
        $this->assertSame($masked, $entry->content['session']['profile']);
        $this->assertSame($masked, $entry->content['response']['profile']);
    }

    public function testRequestWatcherPurgesDeepProgrammaticPayloadAndSessionWithoutLosingTheEntry(): void
    {
        $deep = $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH - 1);

        Route::post('/deep-input', function (Request $request) use ($deep) {
            $request->merge(['deep' => $deep]);
            $request->session()->put('deep', $deep);

            return 'ok';
        })->middleware(StartSession::class);

        $this->post('/deep-input')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame(Telescope::PURGED_VALUE, $entry->content['payload']);
        $this->assertSame(Telescope::PURGED_VALUE, $entry->content['session']);
        $this->assertSame('HTML Response', $entry->content['response']);
    }

    public function testRequestWatcherAppliesExactByteLimit(): void
    {
        $watcher = $this->app->make(RequestWatcher::class, ['options' => ['size_limit' => 1]]);

        $this->assertTrue($watcher->contentWithinLimits(str_repeat('a', 1024)));
        $this->assertFalse($watcher->contentWithinLimits(str_repeat('a', 1025)));
        $this->assertTrue($watcher->contentWithinLimits(str_repeat('é', 512)));
        $this->assertFalse($watcher->contentWithinLimits(str_repeat('é', 513)));
    }

    public function testItStoresAndDisplaysArrayOfRequestAndResponseHeaders(): void
    {
        Route::post('/dashboard', function () {
            /* @phpstan-ignore-next-line */
            return Response::make('success')->withHeaders([
                'X-Foo' => ['third', 'fourth'],
            ]);
        });

        $this->post('/dashboard', [], [
            'X-Bar' => ['first', 'second'],
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('first, second', $entry->content['headers']['x-bar']);
        $this->assertSame('third, fourth', $entry->content['response_headers']['x-foo']);
    }

    public function testUnselectedUploadIsRecordedAsNull(): void
    {
        Route::post('/upload', static function (Request $request): string {
            $request->files->set('avatar', [
                'name' => '', 'tmp_name' => '', 'type' => '', 'size' => 0, 'error' => UPLOAD_ERR_NO_FILE,
            ]);

            return 'ok';
        });

        $this->post('/upload')->assertOk();

        $this->assertSame(['avatar' => null], $this->loadTelescopeEntries()->first()->content['payload']);
    }

    #[RequiresPhpExtension('gd')]
    public function testRequestWatcherHandlesFileUploads(): void
    {
        $image = UploadedFile::fake()->image('avatar.jpg');

        $this->post('fake-upload-file-route', [
            'image' => $image,
        ]);

        $uploadedImage = $this->loadTelescopeEntries()->first()->content['payload']['image'];

        $this->assertSame($image->getClientOriginalName(), $uploadedImage['name']);

        $this->assertSame($image->getSize() / 1000 . 'KB', $uploadedImage['size']);
    }

    #[RequiresPhpExtension('gd')]
    public function testRequestWatcherHandlesUnlinkedFileUploads(): void
    {
        $image = UploadedFile::fake()->image('unlinked-image.jpg');

        unlink($image->getPathName());

        $this->post('fake-upload-file-route', [
            'unlinked-image' => $image,
        ]);

        $uploadedImage = $this->loadTelescopeEntries()->first()->content['payload']['unlinked-image'];

        $this->assertSame($image->getClientOriginalName(), $uploadedImage['name']);

        $this->assertSame('0', $uploadedImage['size']);
    }

    public function testRequestWatcherPlainTextResponse(): void
    {
        Route::get('/fake-plain-text', function () {
            return Response::make(
                'plain telescope response',
                200,
                ['Content-Type' => 'text/plain']
            );
        });

        $this->get('/fake-plain-text')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('GET', $entry->content['method']);
        $this->assertSame(200, $entry->content['response_status']);
        $this->assertSame('plain telescope response', $entry->content['response']);
    }

    #[DataProvider('scalarResponseProvider')]
    public function testRequestWatcherRecordsScalarResponseAsSentUnderAJsonMediaType(string $contentType, string $body, string $recorded): void
    {
        Route::get('/scalar', fn (): HttpResponse => Response::make($body, 200, ['Content-Type' => $contentType]));

        $this->get('/scalar')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame($recorded, $entry->content['response']);
    }

    /**
     * Provide scalar response bodies and their recorded values.
     */
    public static function scalarResponseProvider(): array
    {
        return [
            'zero' => ['application/json', '0', '0'],
            'false' => ['application/json', 'false', 'false'],
            'null' => ['application/json', 'null', 'null'],
            'string' => ['application/json', '"ok"', '"ok"'],
            '+json with charset' => ['application/problem+json; charset=utf-8', '42', '42'],
            'malformed json' => ['application/json', '{"id":', 'HTML Response'],
            'html' => ['text/html', '0', 'HTML Response'],
        ];
    }

    #[WithConfig('telescope.watchers', [
        RequestWatcher::class => [
            'enabled' => true,
            'size_limit' => 1,
        ],
    ])]
    public function testRequestWatcherPurgesOversizedScalarJsonResponse(): void
    {
        Route::get('/scalar', fn (): JsonResponse => response()->json(str_repeat('x', 2000)));

        $this->get('/scalar')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(Telescope::PURGED_VALUE, $entry->content['response']);
    }

    #[WithConfig('telescope.watchers', [RequestWatcher::class => ['size_limit' => 1]])]
    public function testResponseLimitUsesStoredBytesAfterMasking(): void
    {
        $paths = ['path' => str_repeat('/例', 200)];
        Route::get('/paths', fn () => response()->json($paths, options: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Route::get('/tokens', fn () => response()->json(array_fill(0, 60, ['token' => 'x'])));

        $this->get('/paths')->assertSuccessful();
        $this->get('/tokens')->assertSuccessful();

        $responses = $this->loadTelescopeEntries()->pluck('content.response', 'content.uri');
        $this->assertSame($paths, $responses['/paths']);
        $this->assertSame(Telescope::PURGED_VALUE, $responses['/tokens']);
    }

    public function testRequestWatcherRecordsPlainTextPayload(): void
    {
        Route::post('/receive-plain-text', function () {
            return response()->json(['ok' => 'yeah']);
        });

        $this->call(
            'POST',
            '/receive-plain-text',
            server: $this->transformHeadersToServerVars(['Content-type' => 'text/plain']),
            content: 'plain-text-content'
        );

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertSame('POST', $entry->content['method']);
        $this->assertSame('plain-text-content', $entry->content['payload']);
    }

    public function testRequestWatcherReadsStoredViewFields(): void
    {
        View::addNamespace('tests', __DIR__ . '/../Fixtures/views');

        Route::get('/fake-view', function () {
            return Response::make(
                View::make('tests::fake-view', ['items' => [], 'page' => new ViewTopics])
            );
        });

        $this->get('/fake-view')->assertSuccessful();

        $entry = $this->loadTelescopeEntries()->first();
        $this->assertSame(EntryType::REQUEST, $entry->type);
        $this->assertEquals(['Telescope', 'Laravel', 'PHP'], $entry->content['response']['data']['page']['topics']);
    }

    public function testViewDataSharesOneSizeLimit(): void
    {
        View::addNamespace('tests', __DIR__ . '/../Fixtures/views');
        Route::get('/large-view', fn () => View::make('tests::fake-view', [
            'items' => [],
            'first' => str_repeat('a', 33000),
            'second' => (object) ['value' => str_repeat('b', 33000)],
        ]));

        $this->get('/large-view')->assertSuccessful();

        $this->assertSame(Telescope::PURGED_VALUE, $this->loadTelescopeEntries()->sole()->content['response']['data']);
    }

    #[WithConfig('telescope.watchers', [RequestWatcher::class => ['enabled' => true, 'size_limit' => 2]])]
    public function testViewSizeLimitIncludesMasking(): void
    {
        View::addNamespace('tests', __DIR__ . '/../Fixtures/views');
        Route::get('/masked-view', fn () => View::make('tests::fake-view', [
            'items' => [],
            'form' => array_fill(0, 100, ['password' => 'x']),
        ]));

        $this->get('/masked-view')->assertSuccessful();

        $this->assertSame(Telescope::PURGED_VALUE, $this->loadTelescopeEntries()->sole()->content['response']['data']);
    }

    public function testRequestWatcherNormalizesUnsafeViewData(): void
    {
        View::addNamespace('tests', __DIR__ . '/../Fixtures/views');

        Route::get('/unsafe-view-data', fn () => Response::make(View::make('tests::fake-view', [
            'items' => [],
            'number' => NAN,
            'text' => "invalid\xB1",
            'object' => (object) ['number' => INF],
        ])));

        $this->get('/unsafe-view-data')->assertSuccessful();

        $data = $this->loadTelescopeEntries()->first()->content['response']['data'];

        $this->assertSame('NaN', $data['number']);
        $this->assertSame('invalid�', $data['text']);
        $this->assertSame(['number' => 'INF'], $data['object']);
    }

    public function testRequestWatcherPurgesViewDataBeyondTheJsonNestingLimit(): void
    {
        View::addNamespace('tests', __DIR__ . '/../Fixtures/views');

        Route::get('/deep-view-data', fn () => Response::make(View::make('tests::fake-view', [
            'items' => [],
            'deep' => $this->nestedValue(Json::MAXIMUM_NESTING_DEPTH + 1),
        ])));

        $this->get('/deep-view-data')->assertSuccessful();

        $data = $this->loadTelescopeEntries()->first()->content['response']['data'];

        $this->assertSame(Telescope::PURGED_VALUE, $data);
    }

    public function testRequestWatcherStoresFacadeContextWhenPresent(): void
    {
        Route::get('/with-context', fn () => 'ok');

        ContextRepository::getInstance()->add('trace_id', 'abc-123');
        ContextRepository::getInstance()->addHidden('api_key', 'secret');

        $this->get('/with-context');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertIsArray($entry->content['context']);
        $this->assertSame(['trace_id' => 'abc-123'], $entry->content['context']['data']);
        $this->assertArrayNotHasKey('hidden', $entry->content['context']);
    }

    public function testRepositoryEncodingFailureDoesNotInterruptTheRequestOrPublishTheDiagnosticBatch(): void
    {
        Route::get('/invalid-context', function () {
            Telescope::recordLog(IncomingEntry::make(['invalid' => INF]));

            return 'ok';
        });

        $this->get('/invalid-context')->assertSuccessful();

        $this->assertCount(0, $this->loadTelescopeEntries());
    }

    public function testRequestWatcherOmitsFacadeContextWhenAbsent(): void
    {
        Route::get('/no-context', fn () => 'ok');

        $this->get('/no-context');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNull($entry->content['context']);
    }

    public function testRequestWatcherRecordsCoroutineContext(): void
    {
        Route::get('/coroutine', fn () => 'ok');

        $this->get('/coroutine');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertArrayHasKey('coroutine_context', $entry->content);
        $this->assertIsArray($entry->content['coroutine_context']);
    }

    public function testRequestWatcherDescribesCoroutineContextValuesWithoutStoringThem(): void
    {
        $stream = fopen('php://memory', 'r');

        Route::get('/coroutine', function () use ($stream) {
            CoroutineContext::set('__test.token', 'secret-token');
            CoroutineContext::set('__test.stream', $stream);
            CoroutineContext::set('__test.count', 3);
            CoroutineContext::set('__test.enabled', true);

            return 'ok';
        });

        $this->get('/coroutine');

        fclose($stream);

        $context = $this->loadTelescopeEntries()->first()->content['coroutine_context'];

        $this->assertSame('string(12)', $context['__test.token']);
        $this->assertSame('resource (stream)', $context['__test.stream']);
        $this->assertSame(3, $context['__test.count']);
        $this->assertTrue($context['__test.enabled']);
    }

    private function nestedValue(int $depth): array
    {
        $value = 'leaf';

        for ($index = 0; $index < $depth; ++$index) {
            $value = ['value' => $value];
        }

        return $value;
    }
}

class ClosureMiddlewareController implements HasMiddleware
{
    /**
     * Get the middleware that should be assigned to the controller.
     */
    public static function middleware(): array
    {
        return [
            static fn (Request $request, Closure $next): mixed => $next($request),
        ];
    }

    /**
     * Handle the request.
     */
    public function __invoke(): string
    {
        return 'ok';
    }
}

class ViewTopics
{
    public array $topics = ['Telescope', 'Laravel', 'PHP'];
}
