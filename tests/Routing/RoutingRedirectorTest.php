<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing;

use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Session\NullSessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\Uri;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\HeaderBag;

class RoutingRedirectorTest extends TestCase
{
    use VerifiesDoubles;

    protected HeaderBag $headers;

    protected Request $request;

    protected UrlGenerator $url;

    protected Store $session;

    protected Redirector $redirect;

    protected function setUp(): void
    {
        parent::setUp();

        $this->headers = new HeaderBag;

        $this->request = Request::create('/', 'GET');
        $this->request->setRouteResolver(fn (): bool => true);
        $this->request->headers = $this->headers;

        $this->url = Double::for(UrlGenerator::class)->strict();
        $this->url->allows('getRequest')->returns($this->request);
        $this->url->allows('to')->with('bar', [], null)->returns('http://foo.com/bar');
        $this->url->allows('to')->with('bar', [], true)->returns('https://foo.com/bar');
        $this->url->allows('to')->with('login', [], null)->returns('http://foo.com/login');
        $this->url->allows('to')->with('http://foo.com/bar', [], null)->returns('http://foo.com/bar');
        $this->url->allows('to')->with('/', [], null)->returns('http://foo.com/');
        $this->url->allows('to')->with('http://foo.com/bar?signature=secret', [], null)->returns('http://foo.com/bar?signature=secret');

        $this->session = new Store('test', new NullSessionHandler);

        $this->redirect = new Redirector($this->url);
        $this->redirect->setSession($this->session);
    }

    public function testBasicRedirectTo(): void
    {
        $response = $this->redirect->to('bar');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals($this->session, $response->getSession());
    }

    public function testComplexRedirectTo(): void
    {
        $response = $this->redirect->to('bar', 303, ['X-RateLimit-Limit' => 60, 'X-RateLimit-Remaining' => 59], true);

        $this->assertSame('https://foo.com/bar', $response->getTargetUrl());
        $this->assertEquals(303, $response->getStatusCode());
        $this->assertEquals(60, $response->headers->get('X-RateLimit-Limit'));
        $this->assertEquals(59, $response->headers->get('X-RateLimit-Remaining'));
    }

    public function testRedirectToWithUri(): void
    {
        $response = $this->redirect->to(Uri::of('bar'));

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());

        $response = $this->redirect->secure(Uri::of('bar'));

        $this->assertSame('https://foo.com/bar', $response->getTargetUrl());
    }

    public function testGuestAndIntendedRedirectsWithoutASessionStore(): void
    {
        $request = Request::create('http://foo.com/submit', 'POST');
        $redirect = new Redirector(new UrlGenerator(new RouteCollection, $request));

        $this->assertSame('http://foo.com/login', $redirect->guest('login')->getTargetUrl());
        $this->assertSame('http://foo.com/bar', $redirect->intended(static fn () => 'bar')->getTargetUrl());
    }

    public function testGuestPutCurrentUrlInSession(): void
    {
        $this->url->expects('full')->returns('http://foo.com/bar');

        $response = $this->redirect->guest('login');

        $this->assertSame('http://foo.com/login', $response->getTargetUrl());
        $this->assertSame('http://foo.com/bar', $this->session->get('url.intended'));
    }

    #[DataProvider('guestPreviousUrls')]
    public function testGuestPutPreviousUrlInSession(?string $referrer, ?string $previous, ?string $expected): void
    {
        $request = Request::create('http://foo.com/submit', 'POST');
        if ($referrer !== null) {
            $request->headers->set('referer', $referrer);
        }
        if ($previous !== null) {
            $this->session->setPreviousUrl($previous);
        }

        $url = new UrlGenerator(new RouteCollection, $request);
        $url->setSessionResolver(fn () => $this->session);
        $redirect = new Redirector($url);
        $redirect->setSession($this->session);
        $redirect->setIntendedUrl('http://foo.com/abandoned');

        $response = $redirect->guest('login');

        $this->assertSame('http://foo.com/login', $response->getTargetUrl());
        $this->assertSame($expected, $this->session->get('url.intended'));
        $this->assertSame($expected ?? 'http://foo.com/home', $redirect->intended(static fn () => '/home')->getTargetUrl());
    }

    /**
     * Provide inferred return destinations for guest redirects.
     */
    public static function guestPreviousUrls(): array
    {
        return [
            'referrer first' => ['http://foo.com/bar', 'http://foo.com/other', 'http://foo.com/bar'],
            'relative referrer' => ['/bar', null, 'http://foo.com/bar'],
            'other origin' => ['http://other.test/', 'http://foo.com/bar', 'http://foo.com/bar'],
            'session only' => [null, 'http://foo.com/bar', 'http://foo.com/bar'],
            'relative session URL' => [null, '/bar', 'http://foo.com/bar'],
            'empty session URL' => [null, '', null],
            'other session origin' => [null, 'https://foo.com/bar', null],
            'no previous URL' => [null, null, null],
        ];
    }

    public function testIntendedRedirectToIntendedUrlInSession(): void
    {
        $this->session->put('url.intended', 'http://foo.com/bar');

        $response = $this->redirect->intended();

        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
        $this->assertNull($this->session->get('url.intended'));

        $this->session->put('url.intended', 'http://foo.com/bar');
        $response = $this->redirect->intended(fn () => $this->fail('The intended URL already exists.'));

        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testIntendedWithoutIntendedUrlInSession(): void
    {
        // without fallback url
        $response = $this->redirect->intended();
        $this->assertSame('http://foo.com/', $response->getTargetUrl());

        // with a fallback url
        $response = $this->redirect->intended('bar');
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());

        $response = $this->redirect->intended(static fn (): string => 'bar');
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testRefreshRedirectToCurrentUrl(): void
    {
        $this->url->allows('getRequest')->returns(Request::create('/bar'));
        $response = $this->redirect->refresh();
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testBackRedirectToHttpReferer(): void
    {
        $this->headers->set('host', 'foo.com');
        $this->url->expects('previous')->returns('http://foo.com/bar');
        $this->url->allows('to')->with('/')->returns('http://foo.com/');

        $response = $this->redirect->back();

        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testBackRedirectsToRootWhenPreviousUrlIsAnotherOrigin(): void
    {
        $this->headers->set('host', 'foo.com');
        $this->url->expects('previous')->returns('http://evil.com/bar');
        $this->url->allows('to')->with('/')->returns('http://foo.com/');

        $response = $this->redirect->back();

        $this->assertSame('http://foo.com/', $response->getTargetUrl());
    }

    public function testBackRedirectsToFallbackWhenPreviousUrlIsAnotherOrigin(): void
    {
        $this->headers->set('host', 'foo.com');
        $this->url->expects('previous')->with('login')->returns('http://evil.com/bar');
        $this->url->allows('to')->with('login')->returns('http://foo.com/login');

        $response = $this->redirect->back(fallback: 'login');

        $this->assertSame('http://foo.com/login', $response->getTargetUrl());
    }

    public function testBackCanRedirectToAnotherOriginWhenNotEnforcingSameOrigin(): void
    {
        $this->headers->set('host', 'foo.com');
        $this->url->expects('previous')->returns('http://evil.com/bar');

        $response = $this->redirect->back(enforceSameOrigin: false);

        $this->assertSame('http://evil.com/bar', $response->getTargetUrl());
    }

    public function testAwayDoesntValidateTheUrl(): void
    {
        $response = $this->redirect->away('bar');
        $this->assertSame('bar', $response->getTargetUrl());
    }

    public function testAwayWithUri(): void
    {
        $response = $this->redirect->away(Uri::of('https://example.com/path?foo=bar'));

        $this->assertSame('https://example.com/path?foo=bar', $response->getTargetUrl());
    }

    public function testSecureRedirectToHttpsUrl(): void
    {
        $response = $this->redirect->secure('bar');
        $this->assertSame('https://foo.com/bar', $response->getTargetUrl());
    }

    public function testAction(): void
    {
        $this->url->expects('action')->with('bar@index', [])->returns('http://foo.com/bar');
        $response = $this->redirect->action('bar@index');
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testRoute(): void
    {
        $this->url->expects('route')->with('home', [])->returns('http://foo.com/bar');

        $response = $this->redirect->route('home');
        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testRouteAcceptsUrlRoutableParameters(): void
    {
        $parameter = Double::for(UrlRoutable::class)->strict();

        $this->url->expects('route')->with('home', Argument::same($parameter))->returns('http://foo.com/bar');

        $response = $this->redirect->route('home', $parameter);

        $this->assertSame('http://foo.com/bar', $response->getTargetUrl());
    }

    public function testSignedRoute(): void
    {
        $this->url->expects('signedRoute')->with('home', [], null)->returns('http://foo.com/bar?signature=secret');

        $response = $this->redirect->signedRoute('home');
        $this->assertSame('http://foo.com/bar?signature=secret', $response->getTargetUrl());
    }

    public function testTemporarySignedRoute(): void
    {
        $this->url->expects('temporarySignedRoute')->with('home', 10, [])->returns('http://foo.com/bar?signature=secret');

        $response = $this->redirect->temporarySignedRoute('home', 10);
        $this->assertSame('http://foo.com/bar?signature=secret', $response->getTargetUrl());
    }

    public function testItSetsAndGetsValidIntendedUrl(): void
    {
        $result = $this->redirect->setIntendedUrl('http://foo.com/bar');
        $this->assertInstanceOf(Redirector::class, $result);

        $this->assertSame('http://foo.com/bar', $this->redirect->getIntendedUrl());
    }
}
