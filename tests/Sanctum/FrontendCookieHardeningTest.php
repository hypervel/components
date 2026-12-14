<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sanctum;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Session\Middleware\StartSession;
use Hypervel\Testbench\TestCase;
use Symfony\Component\HttpFoundation\Cookie;

class FrontendCookieHardeningTest extends TestCase
{
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            SanctumServiceProvider::class,
        ];
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'session.driver' => 'array',
            'session.http_only' => false,
            'session.same_site' => 'strict',
            'sanctum.stateful_domains' => ['test.com'],
        ]);
    }

    public function testStatefulFrontendRequestForcesSecureSessionCookieAttributes(): void
    {
        $response = $this->handleStatefulFrontendRequest();
        $cookie = $this->responseCookie($response);
        $xsrf = $this->responseCookie($response, 'XSRF-TOKEN');

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertFalse($xsrf->isHttpOnly());
        $this->assertSame('lax', $xsrf->getSameSite());
        $this->assertFalse($this->app->make('config')->get('session.http_only'));
        $this->assertSame('strict', $this->app->make('config')->get('session.same_site'));
    }

    public function testSanctumSessionCookieHonorsApplicationCookieCallbacks(): void
    {
        StartSession::configureSessionCookieUsing(function (Request $request, array $cookie): array {
            $cookie['domain'] = '.example.com';

            return $cookie;
        });

        $response = $this->handleStatefulFrontendRequest();
        $cookie = $this->responseCookie($response);

        $this->assertSame('.example.com', $cookie->getDomain());
        $this->assertSame('.example.com', $this->responseCookie($response, 'XSRF-TOKEN')->getDomain());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
    }

    public function testNonSanctumSessionCookieDoesNotReceiveSanctumHardening(): void
    {
        $request = Request::create('http://localhost/normal', 'GET');

        $response = $this->app->make(StartSession::class)
            ->handle($request, fn () => new Response('ok'));

        $cookie = $this->responseCookie($response);

        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
    }

    protected function handleStatefulFrontendRequest(): Response
    {
        $request = Request::create('http://localhost/probe', 'GET', server: [
            'HTTP_ORIGIN' => 'https://test.com',
        ]);

        return (new EnsureFrontendRequestsAreStateful)
            ->handle($request, fn () => new Response('ok'));
    }

    protected function responseCookie(Response $response, ?string $name = null): Cookie
    {
        $name ??= config('session.cookie');

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        $this->fail("Cookie [{$name}] was not set.");
    }
}
