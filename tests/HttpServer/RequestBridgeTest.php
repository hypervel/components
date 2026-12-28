<?php

declare(strict_types=1);

namespace Hypervel\Tests\HttpServer;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\File;
use Hypervel\Http\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Swoole\Http\Request as SwooleRequest;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

use function base64_encode;
use function file_put_contents;
use function json_decode;
use function mkdir;
use function unlink;

class RequestBridgeTest extends TestCase
{
    use VerifiesDoubles;

    protected string $tempDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDirectory = ParallelTesting::tempDir('RequestBridgeTest');
        (new Filesystem)->deleteDirectory($this->tempDirectory);
        mkdir($this->tempDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    public function testCreateFromSwooleWithGetRequest(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/users'],
            header: ['host' => 'example.com'],
            get: ['page' => '1', 'per_page' => '10'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertInstanceOf(Request::class, $request);
        $this->assertSame('/users', (new ReflectionProperty(SymfonyRequest::class, 'pathInfo'))->getValue($request));
        $this->assertNull((new ReflectionProperty(SymfonyRequest::class, 'method'))->getValue($request));
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/users', $request->getPathInfo());
        $this->assertSame('1', $request->query->get('page'));
        $this->assertSame('10', $request->query->get('per_page'));
    }

    public function testCreateFromSwooleWithPostRequest(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'post', 'request_uri' => '/users'],
            header: ['host' => 'example.com', 'content-type' => 'application/x-www-form-urlencoded'],
            post: ['name' => 'Taylor', 'email' => 'taylor@example.com'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertNull((new ReflectionProperty(SymfonyRequest::class, 'method'))->getValue($request));
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('Taylor', $request->request->get('name'));
        $this->assertSame('taylor@example.com', $request->request->get('email'));
    }

    public function testPathInfoFallsBackWhenMiddlewareRewritesRequestUri(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/original'],
            header: ['host' => 'example.com'],
        ));

        $this->assertSame('', $request->getBaseUrl());
        $request->server->set('REQUEST_URI', '/rewritten');

        $this->assertSame('/rewritten', $request->getPathInfo());
    }

    public function testPathInfoFallsBackForFrontControllerServerParams(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: [
                'request_method' => 'get',
                'request_uri' => '/index.php/users',
                'script_name' => '/index.php',
                'script_filename' => '/var/www/index.php',
            ],
            header: ['host' => 'example.com'],
        ));

        $this->assertNull((new ReflectionProperty(SymfonyRequest::class, 'pathInfo'))->getValue($request));
        $this->assertSame('/users', $request->getPathInfo());
    }

    public function testPathInfoFallsBackForRequestUrisWithFragments(): void
    {
        // Swoole passes 'GET /path#frag HTTP/1.1' through verbatim; Symfony's
        // prepareRequestUri() strips the fragment before deriving the path.
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/path#frag'],
            header: ['host' => 'example.com'],
        ));

        $this->assertNull((new ReflectionProperty(SymfonyRequest::class, 'pathInfo'))->getValue($request));
        $this->assertSame('/path', $request->getPathInfo());
    }

    public function testPathInfoFallsBackForAbsoluteFormRequestUris(): void
    {
        // RFC 7230 §5.3.2 requires servers to accept proxy-style absolute-form
        // targets; Symfony's prepareRequestUri() keeps only the URL path.
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => 'http://example.com/abs'],
            header: ['host' => 'example.com'],
        ));

        $this->assertNull((new ReflectionProperty(SymfonyRequest::class, 'pathInfo'))->getValue($request));
        $this->assertSame('/abs', $request->getPathInfo());
    }

    public function testTrailingSlashIsKeptBeforeAFragment(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/path/#frag'],
            header: ['host' => 'example.com'],
        ));

        $this->assertSame('/path/#frag', $request->server->get('REQUEST_URI'));
        $this->assertSame('/path/', $request->getPathInfo());
    }

    public function testAbsoluteFormRootKeepsItsPath(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => 'http://example.com/'],
            header: ['host' => 'example.com'],
        ));

        $this->assertSame('http://example.com/', $request->server->get('REQUEST_URI'));
        $this->assertSame('/', $request->getPathInfo());
    }

    public function testAbsoluteFormKeepsItsTrailingSlash(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => 'http://example.com/abs/'],
            header: ['host' => 'example.com'],
        ));

        $this->assertSame('http://example.com/abs/', $request->server->get('REQUEST_URI'));
        $this->assertSame('/abs/', $request->getPathInfo());
    }

    public function testCreateFromSwooleWithCookies(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: ['host' => 'example.com'],
            cookie: ['session_id' => 'abc123', 'theme' => 'dark'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('abc123', $request->cookies->get('session_id'));
        $this->assertSame('dark', $request->cookies->get('theme'));
    }

    public function testCreateFromSwooleWithRawJsonBody(): void
    {
        $body = '{"name":"Taylor","age":38,"admin":true,"profile":{"city":"Paris"},"7":"seven","07":null}';

        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'post', 'request_uri' => '/api/users'],
            header: ['host' => 'example.com', 'content-type' => 'application/json'],
            rawContent: $body,
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame($body, $request->getContent());
        $this->assertSame(38, $request->post('age'));
        $this->assertTrue($request->input('admin'));
        $this->assertSame(['city' => 'Paris'], $request->request->all('profile'));
        $this->assertSame(json_decode($body, true), $request->post());

        // The request bag and the JSON payload are the same bag.
        $request->merge(['team' => 'core']);
        $this->assertSame('core', $request->request->get('team'));
        $this->assertSame('core', $request->json('team'));
    }

    public function testCreateFromSwooleWithRawJsonBodyAndMixedCaseContentType(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'post', 'request_uri' => '/api/users'],
            header: ['host' => 'example.com', 'Content-Type' => 'application/vnd.api+json'],
            rawContent: '{"name":"Taylor"}',
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertTrue($request->isJson());
        $this->assertSame('Taylor', $request->post('name'));
        $this->assertSame('Taylor', $request->json('name'));
    }

    public function testCreateFromSwooleWithMalformedJsonBody(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'post', 'request_uri' => '/api/users'],
            header: ['host' => 'example.com', 'content-type' => 'application/json'],
            rawContent: '{"name":',
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('{"name":', $request->getContent());
        $this->assertSame([], $request->post());
    }

    public function testCreateFromSwooleWithEmptyRawContent(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: ['host' => 'example.com'],
            rawContent: false,
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        // false from rawContent() should become null (empty content)
        $this->assertSame('', $request->getContent());
    }

    public function testServerParamsAreUppercased(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: [
                'request_method' => 'get',
                'request_uri' => '/test',
                'server_protocol' => 'HTTP/1.1',
                'remote_addr' => '192.168.1.1',
                'remote_port' => '54321',
                'request_time_float' => 1_700_000_000.123456,
            ],
            header: ['host' => 'example.com'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('192.168.1.1', $request->server->get('REMOTE_ADDR'));
        $this->assertSame('54321', $request->server->get('REMOTE_PORT'));
        $this->assertSame(1_700_000_000.123456, $request->server('REQUEST_TIME_FLOAT'));
        $this->assertSame(1_700_000_000_123_456.0, $request->startedAt()->getPreciseTimestamp(6));
    }

    public function testHeadersGetHttpPrefix(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: [
                'host' => 'example.com',
                'accept' => 'application/json',
                'x-custom-header' => 'custom-value',
                'authorization' => 'Bearer token123',
            ],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('example.com', $request->headers->get('host'));
        $this->assertSame('application/json', $request->headers->get('accept'));
        $this->assertSame('custom-value', $request->headers->get('x-custom-header'));
        $this->assertSame('Bearer token123', $request->headers->get('authorization'));
    }

    public function testRequestsDoNotShareTheirEmptyBags(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: ['host' => 'example.com'],
        );

        $first = RequestBridge::createFromSwoole($swooleRequest);
        $second = RequestBridge::createFromSwoole($swooleRequest);

        foreach (['request', 'query', 'attributes', 'cookies', 'files'] as $bag) {
            $this->assertNotSame($first->{$bag}, $second->{$bag});
        }

        $first->query->set('page', '2');

        $this->assertSame([], $second->query->all());
    }

    #[DataProvider('authorizationHeaderProvider')]
    public function testAuthorizationHeadersMatchSymfonyNormalization(string $authorization): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: ['host' => 'example.com', 'authorization' => $authorization],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);
        $expected = new Request(server: [
            'HTTP_HOST' => 'example.com',
            'HTTP_AUTHORIZATION' => $authorization,
        ]);

        $this->assertSame($expected->headers->all(), $request->headers->all());
    }

    public static function authorizationHeaderProvider(): iterable
    {
        yield 'basic' => ['Basic ' . base64_encode('user:password')];
        yield 'basic in lowercase' => ['basic ' . base64_encode('user:password')];
        yield 'digest' => ['Digest username="user"'];
        yield 'bearer' => ['Bearer token'];
    }

    public function testServerBasicAuthorizationMatchesSymfonyNormalization(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: [
                'request_method' => 'get',
                'request_uri' => '/',
                'php_auth_user' => 'server-user',
                'php_auth_pw' => 'server-password',
            ],
            header: ['host' => 'example.com'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);
        $expected = new Request(server: [
            'HTTP_HOST' => 'example.com',
            'PHP_AUTH_USER' => 'server-user',
            'PHP_AUTH_PW' => 'server-password',
        ]);

        $this->assertSame($expected->headers->all(), $request->headers->all());
    }

    public function testRedirectDigestAuthorizationMatchesSymfonyNormalization(): void
    {
        $authorization = 'Digest username="redirect-user"';
        $swooleRequest = $this->createSwooleRequest(
            server: [
                'request_method' => 'get',
                'request_uri' => '/',
                'redirect_http_authorization' => $authorization,
            ],
            header: ['host' => 'example.com'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);
        $expected = new Request(server: [
            'HTTP_HOST' => 'example.com',
            'REDIRECT_HTTP_AUTHORIZATION' => $authorization,
        ]);

        $this->assertSame($expected->headers->all(), $request->headers->all());
        $this->assertSame($authorization, $request->server->get('PHP_AUTH_DIGEST'));
    }

    public function testMixedCaseAndUnknownHeadersUseGenericNormalization(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: [
                'User-Agent' => 'custom-client',
                'X-Custom-Mixed-Header' => 'custom-value',
                'X_Trace_Id' => 'trace',
            ],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('custom-client', $request->headers->get('user-agent'));
        $this->assertSame('custom-value', $request->headers->get('x-custom-mixed-header'));
        $this->assertSame('trace', $request->headers->get('x-trace-id'));
        $this->assertSame('trace', $request->headers->get('X_Trace_Id'));
        $this->assertSame('trace', $request->server->get('HTTP_X_TRACE_ID'));

        $request->headers->set('X-Trace-Id', [null, 'second']);
        $this->assertNull($request->headers->get('X-Trace-Id', 'fallback'));
        $request->headers->set('X-Trace-Id', []);
        $this->assertSame('fallback', $request->headers->get('X-Trace-Id', 'fallback'));
    }

    public function testNumericHeaderNamesAreNormalizedWithoutTypeError(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: [123 => 'abc'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('abc', $request->server->get('HTTP_123'));
        $this->assertSame('abc', $request->headers->get('123'));
    }

    public function testContentTypeAndContentLengthGetSpecialTreatment(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: [
                'request_method' => 'post',
                'request_uri' => '/',
                'content_md5' => 'checksum',
            ],
            header: [
                'host' => 'example.com',
                'content-type' => 'application/json',
                'content-length' => '42',
            ],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        // content-type and content-length should be available as CONTENT_TYPE / CONTENT_LENGTH
        // (without HTTP_ prefix) — this is the $_SERVER convention
        $this->assertSame('application/json', $request->server->get('CONTENT_TYPE'));
        $this->assertSame('42', $request->server->get('CONTENT_LENGTH'));

        // They should also be accessible via headers (HttpFoundation normalizes from server)
        $this->assertSame('application/json', $request->headers->get('content-type'));
        $this->assertSame('checksum', $request->headers->get('content-md5'));
    }

    public function testCacheControlHeaderRetainsParsedDirectives(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: [
                'host' => 'example.com',
                'cache-control' => 'no-cache, max-age=60',
            ],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertTrue($request->headers->hasCacheControlDirective('no-cache'));
        $this->assertSame('60', $request->headers->getCacheControlDirective('max-age'));
    }

    #[DataProvider('requestUriProvider')]
    public function testRequestUriAndPathKeepTheTargetAsReceived(array $server, string $expectedUri, string $expectedPath): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', ...$server],
            header: ['host' => 'example.com'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        // Like Laravel's, the request keeps its trailing slashes; route matching trims them itself.
        $this->assertSame($expectedUri, $request->server->get('REQUEST_URI'));
        $this->assertSame($expectedUri, $request->getRequestUri());
        $this->assertSame($expectedPath, $request->getPathInfo());
    }

    public static function requestUriProvider(): iterable
    {
        yield 'split query and trailing slash' => [
            ['request_uri' => '/users/', 'query_string' => 'page=1'],
            '/users/?page=1',
            '/users/',
        ];
        yield 'split root query' => [
            ['request_uri' => '/', 'query_string' => 'page=1'],
            '/?page=1',
            '/',
        ];
        yield 'already combined query' => [
            ['request_uri' => '/users/?page=1', 'query_string' => 'page=1'],
            '/users/?page=1',
            '/users/',
        ];
        yield 'all-slash path' => [
            ['request_uri' => '//'],
            '//',
            '//',
        ];
        yield 'all-slash path with split query' => [
            ['request_uri' => '///', 'query_string' => 'page=1'],
            '///?page=1',
            '///',
        ];
    }

    public function testPathWithoutTrailingSlashIsUnchanged(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/api/users'],
            header: ['host' => 'example.com'],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('/api/users', $request->getPathInfo());
    }

    public function testSingleFileUpload(): void
    {
        $tmpFile = $this->tempDirectory . '/avatar';
        file_put_contents($tmpFile, 'file contents');

        try {
            $swooleRequest = $this->createSwooleRequest(
                server: ['request_method' => 'post', 'request_uri' => '/upload'],
                header: ['host' => 'example.com', 'content-type' => 'multipart/form-data'],
                files: [
                    'avatar' => [
                        'tmp_name' => $tmpFile,
                        'name' => 'photo.jpg',
                        'type' => 'image/jpeg',
                        'error' => UPLOAD_ERR_OK,
                        'size' => 12345,
                    ],
                ],
            );

            $request = RequestBridge::createFromSwoole($swooleRequest);

            $file = $request->files->get('avatar');
            $this->assertInstanceOf(UploadedFile::class, $file);
            $this->assertSame('photo.jpg', $file->getClientOriginalName());
            $this->assertSame('image/jpeg', $file->getClientMimeType());
            $this->assertSame(UPLOAD_ERR_OK, $file->getError());

            $moved = $file->move($this->tempDirectory . '/photos', 'folder/photo.jpg');
            $this->assertInstanceOf(File::class, $moved);
            $this->assertSame('photo.jpg', $moved->getBasename());
            $this->assertSame('file contents', $moved->move($this->tempDirectory)->getContent());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testFailedUploadKeepsItsErrorWithoutExposingThePartialFile(): void
    {
        $path = $this->tempDirectory . '/invoice';
        file_put_contents($path, 'partial invoice');

        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            files: [
                'invoice' => [
                    'tmp_name' => $path,
                    'name' => 'invoice.txt',
                    'type' => 'text/plain',
                    'error' => UPLOAD_ERR_CANT_WRITE,
                    'size' => 0,
                ],
            ],
        ));

        $this->assertFalse($request->hasFile('invoice'));
        $this->assertSame(UPLOAD_ERR_CANT_WRITE, $request->file('invoice')->getError());
    }

    public function testFileUploadUsesFullPathWhenAvailable(): void
    {
        $tmpFile = $this->tempDirectory . '/document';
        file_put_contents($tmpFile, 'pdf contents');

        try {
            $swooleRequest = $this->createSwooleRequest(
                server: ['request_method' => 'post', 'request_uri' => '/upload'],
                header: ['host' => 'example.com', 'content-type' => 'multipart/form-data'],
                files: [
                    'document' => [
                        'tmp_name' => $tmpFile,
                        'name' => 'report.pdf',
                        'full_path' => 'documents/reports/report.pdf',
                        'type' => 'application/pdf',
                        'error' => UPLOAD_ERR_OK,
                        'size' => 54321,
                    ],
                ],
            );

            $request = RequestBridge::createFromSwoole($swooleRequest);

            $file = $request->files->get('document');
            $this->assertInstanceOf(UploadedFile::class, $file);
            // Symfony extracts basename for getClientOriginalName()
            $this->assertSame('report.pdf', $file->getClientOriginalName());
            // full_path is preserved in getClientOriginalPath()
            $this->assertSame('documents/reports/report.pdf', $file->getClientOriginalPath());
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testMultiFileUpload(): void
    {
        $tmpFile1 = $this->tempDirectory . '/photo-1';
        $tmpFile2 = $this->tempDirectory . '/photo-2';
        file_put_contents($tmpFile1, 'photo1');
        file_put_contents($tmpFile2, 'photo2');

        try {
            $swooleRequest = $this->createSwooleRequest(
                server: ['request_method' => 'post', 'request_uri' => '/upload'],
                header: ['host' => 'example.com', 'content-type' => 'multipart/form-data'],
                files: [
                    'photos' => [
                        'tmp_name' => [$tmpFile1, $tmpFile2],
                        'name' => ['photo1.jpg', 'photo2.png'],
                        'type' => ['image/jpeg', 'image/png'],
                        'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
                        'size' => [1000, 2000],
                    ],
                ],
            );

            $request = RequestBridge::createFromSwoole($swooleRequest);

            $files = $request->files->get('photos');
            $this->assertIsArray($files);
            $this->assertCount(2, $files);
            $this->assertInstanceOf(UploadedFile::class, $files[0]);
            $this->assertInstanceOf(UploadedFile::class, $files[1]);
            $this->assertSame('photo1.jpg', $files[0]->getClientOriginalName());
            $this->assertSame('photo2.png', $files[1]->getClientOriginalName());
        } finally {
            @unlink($tmpFile1);
            @unlink($tmpFile2);
        }
    }

    public function testCreateFromSwooleWithNullFields(): void
    {
        // Swoole may have null for optional fields
        $swooleRequest = $this->createSwooleRequest(
            server: ['request_method' => 'get', 'request_uri' => '/'],
            header: ['host' => 'example.com'],
            get: null,
            post: null,
            cookie: null,
            files: null,
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertInstanceOf(Request::class, $request);
        $this->assertSame('GET', $request->getMethod());
        $this->assertEmpty($request->query->all());
        $this->assertEmpty($request->request->all());
        $this->assertEmpty($request->cookies->all());
        $this->assertEmpty($request->files->all());
    }

    public function testHeaderHostTakesPriorityOverServerAddress(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: [
                'server_port' => 9501,
                'server_addr' => '127.0.0.1',
                'remote_addr' => '10.0.0.1',
            ],
            header: ['host' => 'hypervel.example.com'],
        ));

        $this->assertSame('hypervel.example.com', $request->getHost());
        $this->assertSame(80, $request->getPort());
    }

    public function testHostFallsBackToServerAddressWithoutHostHeader(): void
    {
        $request = RequestBridge::createFromSwoole($this->createSwooleRequest(
            server: [
                'server_port' => 9501,
                'server_addr' => '192.168.1.100',
            ],
        ));

        $this->assertSame('192.168.1.100', $request->getHost());
    }

    public function testSchemeAndHost(): void
    {
        $swooleRequest = $this->createSwooleRequest(
            server: [
                'request_method' => 'get',
                'request_uri' => '/test',
                'server_port' => '443',
            ],
            header: [
                'host' => 'example.com',
                'x-forwarded-proto' => 'https',
            ],
        );

        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('example.com', $request->getHost());
        $this->assertSame('http', $request->getScheme());

        $swooleRequest->server['https'] = 'on';
        $request = RequestBridge::createFromSwoole($swooleRequest);

        $this->assertSame('https', $request->getScheme());
        $this->assertSame('https://example.com/test', $request->getUri());
    }

    /**
     * Create a mock Swoole request with the given parameters.
     */
    private function createSwooleRequest(
        array $server = [],
        array $header = [],
        ?array $get = null,
        ?array $post = null,
        ?array $cookie = null,
        ?array $files = null,
        string|false $rawContent = false,
    ): SwooleRequest {
        $swooleRequest = Double::for(SwooleRequest::class)->strict();
        $swooleRequest->server = $server;
        $swooleRequest->header = $header;
        $swooleRequest->get = $get;
        $swooleRequest->post = $post;
        $swooleRequest->cookie = $cookie;
        $swooleRequest->files = $files;
        $swooleRequest->allows('rawContent')->returns($rawContent);

        return $swooleRequest;
    }
}
