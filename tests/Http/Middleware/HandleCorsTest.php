<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Middleware;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Http\Middleware\HandleCors;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Tests\TestCase;
use Symfony\Component\HttpFoundation\Exception\ConflictingHeadersException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function array_merge;
use function array_replace;
use function Hypervel\Coroutine\parallel;
use function ltrim;
use function usleep;

class HandleCorsTest extends TestCase
{
    protected array $defaultConfig = [
        'paths' => ['api/*'],
        'supports_credentials' => false,
        'allowed_origins' => ['http://localhost'],
        'allowed_origins_patterns' => [],
        'allowed_headers' => ['X-Custom-1', 'X-Custom-2'],
        'allowed_methods' => ['GET', 'POST'],
        'exposed_headers' => [],
        'max_age' => 0,
    ];

    public function testReturnsAllowOriginHeaderForPreflightWithoutOriginHeader(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Access-Control-Request-Method' => 'POST',
        ]);

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testOptionsAllowOriginAllowed(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testAllowAllOrigins(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://hypervel.org',
            'Access-Control-Request-Method' => 'POST',
        ], ['allowed_origins' => ['*']]);

        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testAllowAllOriginsWildcardPattern(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://test.hypervel.org',
            'Access-Control-Request-Method' => 'POST',
        ], ['allowed_origins' => ['*.hypervel.org']]);

        $this->assertSame('http://test.hypervel.org', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testOriginsWildcardIncludesNestedSubdomains(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://api.service.test.hypervel.org',
            'Access-Control-Request-Method' => 'POST',
        ], ['allowed_origins' => ['*.hypervel.org']]);

        $this->assertSame('http://api.service.test.hypervel.org', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testWildcardOriginsNoMatch(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://test.symfony.com',
            'Access-Control-Request-Method' => 'POST',
        ], ['allowed_origins' => ['*.hypervel.org']]);

        $this->assertSame('', $response->headers->get('Access-Control-Allow-Origin', ''));
    }

    public function testOptionsAllowOriginNotAllowed(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://otherhost',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testAllowMethodForNonPreflightHasNoAllowMethodsHeader(): void
    {
        $response = $this->dispatchRequest('POST', 'api/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
        ]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Methods'));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAllowHeaderAllowedOptions(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'x-custom-1, x-custom-2',
        ]);

        $this->assertSame('x-custom-1, x-custom-2', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testAllowHeaderAllowedWildcardOptions(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'x-custom-3',
        ], ['allowed_headers' => ['*']]);

        $this->assertSame('x-custom-3', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame(204, $response->getStatusCode());
    }

    public function testAllowHeaderNotAllowedOptions(): void
    {
        $response = $this->dispatchPreflight('api/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'x-custom-3',
        ]);

        $this->assertSame('x-custom-1, x-custom-2', $response->headers->get('Access-Control-Allow-Headers'));
    }

    public function testNonMatchingPathPassesThrough(): void
    {
        // path doesn't match 'api/*' — middleware should not add CORS headers
        $response = $this->dispatchRequest('POST', 'web/ping', [
            'Origin' => 'http://localhost',
        ]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testNumericHostDoesNotSelectAPathByIndex(): void
    {
        $response = $this->dispatchRequest('GET', 'api/ping', [
            'Host' => '1',
            'Origin' => 'http://localhost',
        ], ['paths' => ['api/*', 'sanctum/csrf-cookie']]);

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testErrorResponseStillReceivesCorsHeaders(): void
    {
        $response = $this->dispatchRequest('POST', 'api/error', [
            'Origin' => 'http://localhost',
        ], status: 500);

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(500, $response->getStatusCode());
    }

    public function testAResolverNeedsNoCorsConfiguration(): void
    {
        $container = new Container;
        $container->instance('config', new Repository([]));

        HandleCors::resolveConfigUsing(fn () => $this->defaultConfig);

        try {
            $response = (new HandleCors($container))->handle(
                $this->makeRequest('OPTIONS', 'api/ping', [
                    'Origin' => 'http://localhost',
                    'Access-Control-Request-Method' => 'POST',
                ]),
                fn () => new Response('', 200),
            );

            $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
        } finally {
            HandleCors::flushState();
        }
    }

    public function testConfigurationChangedAfterTheMiddlewareWasCreatedApplies(): void
    {
        $container = $this->makeContainer($this->defaultConfig);
        $middleware = new HandleCors($container);

        $container->make('config')->set('cors.allowed_origins', ['http://changed.test']);

        $response = $middleware->handle(
            $this->makeRequest('OPTIONS', 'api/ping', [
                'Origin' => 'http://changed.test',
                'Access-Control-Request-Method' => 'POST',
            ]),
            fn () => new Response('', 200),
        );

        $this->assertSame('http://changed.test', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testSkipWhenCallbackBypassesMiddleware(): void
    {
        $resolverCalled = false;

        HandleCors::resolveConfigUsing(function () use (&$resolverCalled) {
            $resolverCalled = true;

            return $this->defaultConfig;
        });
        HandleCors::skipWhen(fn () => true);

        try {
            $response = $this->dispatchPreflight('api/ping', [
                'Origin' => 'http://localhost',
                'Access-Control-Request-Method' => 'POST',
            ]);

            $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
            $this->assertFalse($resolverCalled);
        } finally {
            HandleCors::flushState();
        }
    }

    public function testResolveConfigUsingControlsPathsAndOptionsOncePerRequest(): void
    {
        $resolverCalls = 0;

        HandleCors::resolveConfigUsing(function (Request $request) use (&$resolverCalls) {
            ++$resolverCalls;

            return array_merge($this->defaultConfig, [
                'paths' => ['tenant/*'],
                'allowed_origins' => ['http://custom.example.com'],
            ]);
        });

        try {
            $response = $this->dispatchPreflight('tenant/ping', [
                'Origin' => 'http://custom.example.com',
                'Access-Control-Request-Method' => 'POST',
            ]);

            $this->assertSame('http://custom.example.com', $response->headers->get('Access-Control-Allow-Origin'));
            $this->assertSame(204, $response->getStatusCode());
            $this->assertContains('Origin', $response->getVary());
            $this->assertSame(1, $resolverCalls);

            $actual = $this->dispatchRequest('GET', 'tenant/ping', ['Origin' => 'http://custom.example.com']);
            $this->assertContains('Origin', $actual->getVary());
            $this->assertSame(2, $resolverCalls);
        } finally {
            HandleCors::flushState();
        }
    }

    public function testResolverWithoutPathsFailsClosed(): void
    {
        $config = $this->defaultConfig;
        unset($config['paths']);

        HandleCors::resolveConfigUsing(fn () => $config);

        try {
            $response = $this->dispatchPreflight('api/ping', [
                'Origin' => 'http://localhost',
                'Access-Control-Request-Method' => 'POST',
            ]);

            $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
            $this->assertSame(200, $response->getStatusCode());
        } finally {
            HandleCors::flushState();
        }
    }

    public function testResolverSupportsHostSpecificPaths(): void
    {
        HandleCors::resolveConfigUsing(fn () => array_merge($this->defaultConfig, [
            'paths' => [
                'tenant.example.com' => ['tenant/*'],
                'api/*',
            ],
        ]));

        try {
            $request = Request::create('http://tenant.example.com/tenant/ping', 'OPTIONS');
            $request->headers->set('Origin', 'http://localhost');
            $request->headers->set('Access-Control-Request-Method', 'POST');

            $response = $this->makeMiddleware(['paths' => ['static/*']])->handle(
                $request,
                fn () => new Response('', 200),
            );

            $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
            $this->assertSame(204, $response->getStatusCode());
        } finally {
            HandleCors::flushState();
        }
    }

    public function testStockMiddlewareDoesNotLeakBetweenConcurrentCoroutines(): void
    {
        // Two concurrent requests through the same stock middleware with uniform
        // config — each should resolve independently. Catches any unexpected
        // shared state we may have missed in the fresh-per-request design.
        $middleware = $this->makeMiddleware([
            'paths' => ['api/*'],
            'allowed_origins' => ['http://localhost', 'http://other.test'],
        ]);

        [$resultA, $resultB] = parallel([
            function () use ($middleware) {
                $request = $this->makeRequest('OPTIONS', 'api/ping', [
                    'Origin' => 'http://localhost',
                    'Access-Control-Request-Method' => 'POST',
                ]);

                usleep(5000);
                $response = $middleware->handle($request, fn () => new Response('', 200));
                usleep(5000);

                return $response->headers->get('Access-Control-Allow-Origin');
            },
            function () use ($middleware) {
                usleep(2500);

                $request = $this->makeRequest('OPTIONS', 'api/ping', [
                    'Origin' => 'http://other.test',
                    'Access-Control-Request-Method' => 'GET',
                ]);

                $response = $middleware->handle($request, fn () => new Response('', 200));
                usleep(5000);

                return $response->headers->get('Access-Control-Allow-Origin');
            },
        ]);

        $this->assertSame('http://localhost', $resultA, 'Coroutine A saw the wrong origin in its preflight response.');
        $this->assertSame('http://other.test', $resultB, 'Coroutine B saw the wrong origin in its preflight response.');
    }

    /**
     * Build a HandleCors instance backed by a fresh Container + Config.
     */
    protected function makeMiddleware(array $overrides = []): HandleCors
    {
        $config = array_replace($this->defaultConfig, $overrides);

        return new HandleCors($this->makeContainer($config));
    }

    protected function makeContainer(array $corsConfig): Container
    {
        $container = new Container;
        $container->instance('config', new Repository(['cors' => $corsConfig]));

        return $container;
    }

    public function testPathsWrittenAsAbsoluteUrlsStillMatch(): void
    {
        $response = $this->dispatchPreflight('admin/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
        ], ['paths' => ['http://localhost/admin/*']]);

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testPathsWrittenAsAbsoluteUrlsDoNotMatchOtherPaths(): void
    {
        $response = $this->dispatchPreflight('public/ping', [
            'Origin' => 'http://localhost',
            'Access-Control-Request-Method' => 'POST',
        ], ['paths' => ['http://localhost/admin/*']]);

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function testPathSubjectsAreResolvedOnceAcrossMultipleCorsPatterns(): void
    {
        $request = CountingCorsRequest::create('http://localhost/api/ping', 'OPTIONS');
        $request->headers->set('Origin', 'http://localhost');
        $request->headers->set('Access-Control-Request-Method', 'POST');

        $response = $this->makeMiddleware([
            'paths' => ['http://other.test/*', '*/missing', 'also-missing', 'api/*'],
        ])->handle($request, fn () => new Response('', 200));

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(1, $request->fullUrlCalls);
        $this->assertSame(1, $request->decodedPathCalls);
    }

    public function testConflictingForwardedHeadersAreRejectedForCorsPathPatterns(): void
    {
        $request = Request::create('http://localhost/api/ping', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_FORWARDED' => 'for=1.2.3.4;proto=https',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]);
        RequestContext::set($request);
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_FORWARDED | Request::HEADER_X_FORWARDED_PROTO);

        $this->expectException(ConflictingHeadersException::class);

        $this->makeMiddleware(['paths' => ['api/*']])->handle($request, fn () => new Response('', 200));
    }

    public function testAbsoluteCorsUrlMatchDoesNotResolveTheDecodedPath(): void
    {
        $request = CountingCorsRequest::create('http://localhost/admin/ping', 'OPTIONS');
        $request->headers->set('Origin', 'http://localhost');
        $request->headers->set('Access-Control-Request-Method', 'POST');

        $response = $this->makeMiddleware([
            'paths' => ['http://localhost/admin/*'],
        ])->handle($request, fn () => new Response('', 200));

        $this->assertSame('http://localhost', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame(1, $request->fullUrlCalls);
        $this->assertSame(0, $request->decodedPathCalls);
    }

    protected function makeRequest(string $method, string $path, array $headers = []): Request
    {
        $request = Request::create('http://localhost/' . ltrim($path, '/'), $method);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    protected function dispatchPreflight(string $path, array $headers, array $configOverrides = []): SymfonyResponse
    {
        return $this->makeMiddleware($configOverrides)->handle(
            $this->makeRequest('OPTIONS', $path, $headers),
            fn () => new Response('', 200),
        );
    }

    protected function dispatchRequest(string $method, string $path, array $headers, array $configOverrides = [], int $status = 200): SymfonyResponse
    {
        return $this->makeMiddleware($configOverrides)->handle(
            $this->makeRequest($method, $path, $headers),
            fn () => new Response('', $status),
        );
    }
}

class CountingCorsRequest extends Request
{
    public int $fullUrlCalls = 0;

    public int $decodedPathCalls = 0;

    public function fullUrl(): string
    {
        ++$this->fullUrlCalls;

        return parent::fullUrl();
    }

    public function decodedPath(): string
    {
        ++$this->decodedPathCalls;

        return parent::decodedPath();
    }
}
