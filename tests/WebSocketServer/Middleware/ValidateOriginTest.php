<?php

declare(strict_types=1);

namespace Hypervel\Tests\WebSocketServer\Middleware;

use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use Hypervel\Tests\TestCase;
use Hypervel\WebSocketServer\Middleware\ValidateOrigin;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use function explode;

class ValidateOriginTest extends TestCase
{
    public function testHandshakeWithoutAnOriginHeaderIsAllowed(): void
    {
        $this->assertSame(101, $this->handle($this->request())->getStatusCode());
    }

    #[DataProvider('sameOrigins')]
    public function testHandshakeFromTheRequestsOwnOriginIsAllowed(string $url, string $origin): void
    {
        $this->assertSame(101, $this->handle($this->request($origin, $url))->getStatusCode());
    }

    /**
     * Provide request URLs with an Origin header naming the same origin.
     */
    public static function sameOrigins(): array
    {
        return [
            'default port' => ['https://example.com/socket', 'https://example.com'],
            'custom port' => ['https://example.com:8443/socket', 'https://example.com:8443'],
            'host case' => ['https://example.com/socket', 'https://EXAMPLE.com'],
        ];
    }

    #[DataProvider('rejectedOrigins')]
    public function testHandshakeFromAnotherOriginIsRejected(array|string $origin): void
    {
        $this->expectException(AccessDeniedHttpException::class);
        $this->expectExceptionMessage('The request origin is not allowed.');

        $this->handle($this->request($origin));
    }

    /**
     * Provide Origin header values that do not name the request's own origin.
     */
    public static function rejectedOrigins(): array
    {
        return [
            'other site' => ['https://evil.test'],
            'sibling subdomain' => ['https://other.example.com'],
            'other scheme' => ['http://example.com'],
            'other port' => ['https://example.com:8443'],
            'opaque origin' => ['null'],
            'malformed' => ['https://example.com/'],
            'duplicate header' => [['https://example.com', 'https://example.com']],
        ];
    }

    public function testHandshakeBehindATrustedProxyComparesTheForwardedOrigin(): void
    {
        $request = $this->request('https://example.com', 'http://example.com/socket');
        $request->server->set('REMOTE_ADDR', '10.0.0.1');
        $request->headers->set('X-Forwarded-Proto', 'https');
        RequestContext::set($request);
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_PROTO);

        $this->assertSame(101, $this->handle($request)->getStatusCode());
    }

    public function testAdditionalOriginsAreAllowed(): void
    {
        $middleware = ValidateOrigin::allow('https://admin.example.com', 'https://app.example.net:8443/');

        $this->assertSame(ValidateOrigin::class, ValidateOrigin::allow());
        $this->assertSame(
            ValidateOrigin::class . ':https://admin.example.com,https://app.example.net:8443/',
            $middleware
        );

        $origins = explode(',', explode(':', $middleware, 2)[1]);

        $this->assertSame(101, $this->handle($this->request('https://admin.example.com'), ...$origins)->getStatusCode());
        $this->assertSame(101, $this->handle($this->request('https://app.example.net:8443'), ...$origins)->getStatusCode());
        $this->assertSame(101, $this->handle($this->request('https://example.com'), ...$origins)->getStatusCode());
    }

    public function testAdditionalOriginsDoNotAllowOtherOrigins(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->handle($this->request('https://evil.test'), 'https://admin.example.com');
    }

    public function testAnAllowedOriginWithAPathNeverMatches(): void
    {
        $this->expectException(AccessDeniedHttpException::class);

        $this->handle($this->request('https://admin.example.com'), 'https://admin.example.com/app');
    }

    #[DataProvider('wildcardOrigins')]
    public function testWildcardAllowsEveryOrigin(array|string $origin): void
    {
        $this->assertSame(101, $this->handle($this->request($origin), '*')->getStatusCode());
    }

    /**
     * Provide Origin header values that only the wildcard allows.
     */
    public static function wildcardOrigins(): array
    {
        return [
            'other site' => ['https://evil.test'],
            'opaque origin' => ['null'],
        ];
    }

    /**
     * Create a handshake request with the given Origin header values.
     *
     * @param null|list<string>|string $origin
     */
    protected function request(array|string|null $origin = null, string $url = 'https://example.com/socket'): Request
    {
        $request = Request::create($url);

        if ($origin !== null) {
            $request->headers->set('Origin', $origin);
        }

        return $request;
    }

    /**
     * Run the middleware around an accepted handshake.
     */
    protected function handle(Request $request, string ...$origins): Response
    {
        return (new ValidateOrigin)->handle(
            $request,
            static fn (): Response => new Response('', Response::HTTP_SWITCHING_PROTOCOLS),
            ...$origins,
        );
    }
}
