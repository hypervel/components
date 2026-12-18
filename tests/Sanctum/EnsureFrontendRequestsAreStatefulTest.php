<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Cookie\Middleware\AddQueuedCookiesToResponse;
use Hypervel\Cookie\Middleware\EncryptCookies;
use Hypervel\Foundation\Http\Middleware\PreventRequestForgery;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use TypeError;

use function array_slice;

class EnsureFrontendRequestsAreStatefulTest extends TestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('sanctum.stateful_domains', ['test.com', '*.test.com']);
    }

    public function testRequestFromFrontendIsIdentified(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://test.com']);

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testRequestNotFromFrontend(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://wrong.com']);

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testLiteralDomainDoesNotAcceptInvalidUtf8InTheReferer(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => "https://test.com/\xFF"]);

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testCurrentHostIsValidatedEvenWhenAnEarlierDomainMatches(): void
    {
        config(['sanctum.stateful_domains' => ['test.com', Sanctum::$currentRequestHostPlaceholder]]);
        $request = Request::create('http://localhost', server: ['HTTP_ORIGIN' => 'https://test.com']);
        $request->headers->set('host', 'invalid host');

        $this->expectException(SuspiciousOperationException::class);

        EnsureFrontendRequestsAreStateful::fromFrontend($request);
    }

    public function testOriginFallback(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_ORIGIN' => 'test.com']);

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testWildcardDomainMatching(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://subdomain.test.com']);

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testRequestsWithoutRefererOrOrigin(): void
    {
        $request = Request::create('http://localhost');

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulRequestsCanBeResolvedDirectly(): void
    {
        $request = Request::create('http://api.example.com');

        EnsureFrontendRequestsAreStateful::resolveStatefulRequestsUsing(function (Request $currentRequest): bool {
            $this->assertSame('api.example.com', $currentRequest->getHost());

            return true;
        });

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulRequestResolverTakesPrecedenceOverDomainResolution(): void
    {
        $domainResolverCalled = false;
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://wrong.com']);

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            function (Request $request) use (&$domainResolverCalled): array {
                $domainResolverCalled = true;

                return ['wrong.com'];
            }
        );
        EnsureFrontendRequestsAreStateful::resolveStatefulRequestsUsing(
            fn (Request $request): bool => false
        );

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
        $this->assertFalse($domainResolverCalled);
    }

    public function testStatefulRequestResolverMustReturnBoolean(): void
    {
        EnsureFrontendRequestsAreStateful::resolveStatefulRequestsUsing(
            fn (Request $request): string => 'stateful'
        );

        $this->expectException(TypeError::class);

        EnsureFrontendRequestsAreStateful::fromFrontend(
            Request::create('http://api.example.com')
        );
    }

    public function testFlushStateClearsBothStatefulResolvers(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://test.com']);

        EnsureFrontendRequestsAreStateful::resolveStatefulRequestsUsing(
            fn (Request $request): bool => false
        );
        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            fn (Request $request): array => ['wrong.com']
        );

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));

        EnsureFrontendRequestsAreStateful::flushState();

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulDomainsCanBeResolvedUsingCallback(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://custom.example.com']);

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            fn (Request $request): array => ['custom.example.com']
        );

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulDomainsResolverReceivesCurrentRequest(): void
    {
        $request = Request::create('http://api.example.com', server: ['HTTP_REFERER' => 'https://frontend.example.com']);

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(function (Request $request): array {
            $this->assertSame('api.example.com', $request->getHost());

            return ['frontend.example.com'];
        });

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulDomainsResolverCanBeCleared(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://custom.example.com']);

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            fn (Request $request): array => ['custom.example.com']
        );

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));

        EnsureFrontendRequestsAreStateful::flushState();

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulDomainsResolverIgnoresInvalidEntriesAndResolvesCurrentHost(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://custom.example.com']);

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            fn (Request $request): array => [null, '', 'custom.example.com', Sanctum::$currentRequestHostPlaceholder]
        );

        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));

        $request->headers->set('referer', 'http://localhost/profile');
        $this->assertTrue(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testStatefulDomainsResolverIgnoresNonArrayResults(): void
    {
        $request = Request::create('http://localhost', server: ['HTTP_REFERER' => 'https://custom.example.com']);

        EnsureFrontendRequestsAreStateful::resolveStatefulDomainsUsing(
            fn (Request $request): mixed => null
        );

        $this->assertFalse(EnsureFrontendRequestsAreStateful::fromFrontend($request));
    }

    public function testMiddlewareDoesNotMutateSessionConfig(): void
    {
        $this->app->make('config')->set([
            'session.http_only' => false,
            'session.same_site' => 'strict',
        ]);

        $request = Request::create('http://localhost', server: ['HTTP_ORIGIN' => 'https://wrong.com']);

        (new EnsureFrontendRequestsAreStateful)->handle($request, fn () => new Response('ok'));

        $this->assertFalse($this->app->make('config')->get('session.http_only'));
        $this->assertSame('strict', $this->app->make('config')->get('session.same_site'));
    }

    public function testFrontendMiddlewareOnlyOmitsMissingEntriesAndDeduplicatesStrictly(): void
    {
        config([
            'sanctum.middleware' => [
                'encrypt_cookies' => StartSession::class,
                'validate_csrf_token' => false,
                'authenticate_session' => null,
            ],
        ]);

        $middleware = (new EnsureFrontendRequestsAreStatefulFixture)->middleware();

        $this->assertInstanceOf(Closure::class, $middleware[0]);
        $this->assertSame([
            StartSession::class,
            AddQueuedCookiesToResponse::class,
            false,
        ], array_slice($middleware, 1));
    }

    public function testNullCookieAndCsrfMiddlewareEntriesAreOmittedWithoutFallbacks(): void
    {
        config([
            'sanctum.middleware' => [
                'encrypt_cookies' => null,
                'validate_csrf_token' => null,
                'authenticate_session' => 'custom-authenticate-session',
            ],
        ]);

        $middleware = (new EnsureFrontendRequestsAreStatefulFixture)->middleware();

        $this->assertSame([
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            'custom-authenticate-session',
        ], array_slice($middleware, 1));
    }

    public function testMissingMiddlewareMembersUseTheirDefaults(): void
    {
        config(['sanctum.middleware' => []]);

        $middleware = (new EnsureFrontendRequestsAreStatefulFixture)->middleware();

        $this->assertSame([
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            PreventRequestForgery::class,
        ], array_slice($middleware, 1));
    }
}

class EnsureFrontendRequestsAreStatefulFixture extends EnsureFrontendRequestsAreStateful
{
    /**
     * Get the frontend middleware list.
     */
    public function middleware(): array
    {
        return $this->frontendMiddleware();
    }
}
