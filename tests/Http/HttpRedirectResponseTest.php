<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http;

use ArgumentCountError;
use BadMethodCallException;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Session\NullSessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function parse_url;
use function str_starts_with;

class HttpRedirectResponseTest extends TestCase
{
    use VerifiesDoubles;

    public function testToResponseReturnsTheSameInstance(): void
    {
        $response = new RedirectResponse('foo.bar');

        $this->assertSame($response, $response->toResponse(Request::create('/')));
    }

    public function testHeaderOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $this->assertNull($response->headers->get('foo'));
        $response->header('foo', 'bar');
        $this->assertSame('bar', $response->headers->get('foo'));
        $response->header('foo', 'baz', false);
        $this->assertSame('bar', $response->headers->get('foo'));
        $response->header('foo', 'baz');
        $this->assertSame('baz', $response->headers->get('foo'));
    }

    public function testWithOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $session = Double::for(Store::class)->strict();
        $response->setSession($session);
        $session->expects('flash')->with('0', 'name');
        $session->expects('flash')->with('1', 'age');
        $response->with(['name', 'age']);
    }

    public function testWithAssociativeArrayOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $session = Double::for(Store::class)->strict();
        $session->expects('flash')->with('name', 'Taylor');
        $response->setSession($session);
        $response->with(['name' => 'Taylor']);
    }

    public function testWithCookieOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertSame($response, $response->withCookie(new Cookie('foo', 'bar')));
        $cookies = $response->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('foo', $cookies[0]->getName());
        $this->assertSame('bar', $cookies[0]->getValue());
    }

    public function testFragmentIdentifierOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');

        $response->withFragment('foo');
        $this->assertSame('foo', parse_url($response->getTargetUrl(), PHP_URL_FRAGMENT));

        $response->withFragment('#bar');
        $this->assertSame('bar', parse_url($response->getTargetUrl(), PHP_URL_FRAGMENT));

        $response->withoutFragment();
        $this->assertNull(parse_url($response->getTargetUrl(), PHP_URL_FRAGMENT));
    }

    public function testInputOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'POST', ['name' => 'Taylor', 'age' => 26, 'password' => 'secret']));
        $session = new Store('test', new NullSessionHandler);
        $response->setSession($session);
        $response->withInput();

        $this->assertSame(['name' => 'Taylor', 'age' => 26], $session->getOldInput());
        $this->assertContains('_old_input', $session->get('_flash.new', []));

        $user = [
            'current_password' => 'secret',
            'password_confirmation' => 'secret',
            'recovery_code' => 'secret',
            'photo' => new UploadedFile(__FILE__, 'photo.jpg', test: true),
        ];
        $profile = ['code' => 'ABC'];
        $session->flashInput(['user' => &$user, 'profile' => &$profile]);
        $this->assertArrayHasKey('current_password', $user);
        $user['password'] = 'changed';
        $profile['password'] = 'changed';
        $this->assertSame(['user' => [], 'profile' => ['code' => 'ABC']], $session->getOldInput());
        $session->flashInput([]);
        $this->assertSame([], $session->getOldInput());
    }

    #[TestWith(['withInput', [['name' => 'wrong source']]])]
    #[TestWith(['onlyInput', ['name', 'email']])]
    #[TestWith(['exceptInput', ['name', 'email']])]
    #[TestWith(['flashOnly', ['name', 'email']])]
    #[TestWith(['flashExcept', ['name', 'email']])]
    public function testExtraInputArgumentsFailBeforeFlashing(string $method, array $arguments): void
    {
        $target = str_starts_with($method, 'flash') ? Request::create('/') : new RedirectResponse('/');
        $this->expectException(ArgumentCountError::class);
        $target->{$method}(...$arguments);
    }

    public function testWithCookies(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $response->withCookies([
            new Cookie('name', 'milwad'),
        ]);

        $this->assertSame('name', $response->headers->getCookies()[0]->getName());
        $this->assertSame('milwad', $response->headers->getCookies()[0]->getValue());
    }

    public function testOnlyInputOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $session = new Store('test', new NullSessionHandler);
        $response->setSession($session);
        $response->onlyInput('name');

        $this->assertSame(['name' => 'Taylor'], $session->getOldInput());
        $this->assertContains('_old_input', $session->get('_flash.new', []));
    }

    public function testExceptInputOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $session = new Store('test', new NullSessionHandler);
        $response->setSession($session);
        $response->exceptInput(['age']);

        $this->assertSame(['name' => 'Taylor'], $session->getOldInput());
        $this->assertContains('_old_input', $session->get('_flash.new', []));
    }

    public function testFlashingErrorsOnRedirect(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $session = new Store('test', new NullSessionHandler);
        $response->setSession($session);
        $provider = Double::for(MessageProvider::class)->strict();
        $provider->expects('getMessageBag')->returns(new MessageBag(['name' => ['required']]));
        $response->withErrors($provider);

        $this->assertContains('errors', $session->get('_flash.new', []));
        $errors = $session->get('errors');
        $this->assertInstanceOf(ViewErrorBag::class, $errors);
        $this->assertSame(['required'], $errors->getBag('default')->get('name'));
    }

    public function testCanEnforceSameOriginWhenSameOrigin(): void
    {
        $response = new RedirectResponse('https://example.com/foo/bar');
        $response->setRequest(Request::create('https://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('https://example.com/foo/bar', $response->getTargetUrl());
    }

    public function testCanEnforceSameOriginWhenSameOriginAndCustomPort(): void
    {
        $response = new RedirectResponse('https://example.com:1/foo/bar');
        $response->setRequest(Request::create('https://example.com:1/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('https://example.com:1/foo/bar', $response->getTargetUrl());
    }

    public function testCanEnforceSameOriginWhenNotSameScheme(): void
    {
        $response = new RedirectResponse('https://example.com/foo/bar');
        $response->setRequest(Request::create('http://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('fallback', $response->getTargetUrl());
    }

    public function testCanEnforceSameOriginWhenNotSameHostname(): void
    {
        $response = new RedirectResponse('https://example.com/foo/bar');
        $response->setRequest(Request::create('https://example2.com/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('fallback', $response->getTargetUrl());
    }

    public function testCanEnforceSameOriginWhenNotSamePort(): void
    {
        $response = new RedirectResponse('https://example.com:1/foo/bar');
        $response->setRequest(Request::create('https://example.com:2/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('fallback', $response->getTargetUrl());
    }

    public function testCanEnforceSameOriginWhenNotSameSchemeAndSchemeValidationIsDisabled(): void
    {
        $response = new RedirectResponse('https://example.com/foo/bar');
        $response->setRequest(Request::create('http://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback', validateScheme: false);

        $this->assertSame('https://example.com/foo/bar', $response->getTargetUrl());
    }

    public function testCanEnforceSameOriginWhenNotSamePortAndPortValidationIsDisabled(): void
    {
        $response = new RedirectResponse('https://example.com:1/foo/bar');
        $response->setRequest(Request::create('https://example.com:2/baz/buzz'));
        $response->enforceSameOrigin('fallback', validatePort: false);

        $this->assertSame('https://example.com:1/foo/bar', $response->getTargetUrl());
    }

    #[DataProvider('ambiguousTargetUrlProvider')]
    public function testEnforceSameOriginRejectsAmbiguousTargets(string $url): void
    {
        $response = new RedirectResponse('https://example.test');
        $response->setTargetUrl($url);
        $response->setRequest(Request::create('https://example.test/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('fallback', $response->getTargetUrl());
        $this->assertSame('fallback', $response->headers->get('Location'));
    }

    /**
     * Provide redirect targets containing ambiguous delimiters or whitespace.
     */
    public static function ambiguousTargetUrlProvider(): array
    {
        return [
            'backslash in userinfo' => ['https://example.test\@example.test'],
            'backslash in path' => ['https://example.test/foo\bar'],
            'backslashes after scheme' => ['https:\\\example.test'],
            'leading backslashes' => ['\\\example.test'],
            'slash backslash' => ['/\example.test'],
            'tab in authority' => ["https://example.test\t@example.test"],
            'newline in authority' => ["https://example.test\n@example.test"],
            'leading whitespace' => [' https://example.test'],
            'null byte' => ["https://example.test\0@example.test"],
        ];
    }

    public function testEnforceSameOriginRemovesUserInfoContainingPercentEncodedBackslash(): void
    {
        $response = new RedirectResponse('https://evil.com%5C@example.com/foo');
        $response->setRequest(Request::create('https://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('https://example.com/foo', $response->getTargetUrl());
        $this->assertSame('https://example.com/foo', $response->headers->get('Location'));
    }

    #[DataProvider('sameOriginTargetUrlProvider')]
    public function testEnforceSameOriginRebuildsTargetFromParsedComponents(string $url, string $expected): void
    {
        $response = new RedirectResponse('https://example.com');
        $response->setTargetUrl($url);
        $response->setRequest(Request::create('https://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame($expected, $response->getTargetUrl());
        $this->assertSame($expected, $response->headers->get('Location'));
    }

    /**
     * Provide same-origin redirect targets and their rebuilt URLs.
     */
    public static function sameOriginTargetUrlProvider(): array
    {
        return [
            'no path' => ['https://example.com', 'https://example.com'],
            'path, query and fragment' => ['https://example.com/foo?bar=baz#qux', 'https://example.com/foo?bar=baz#qux'],
            'user information' => ['https://user@example.com/foo', 'https://example.com/foo'],
            'user information with password' => ['https://user:secret@example.com/foo', 'https://example.com/foo'],
            'host in userinfo' => ['https://evil.com@example.com/foo', 'https://example.com/foo'],
            'uppercase host' => ['https://EXAMPLE.COM/foo', 'https://example.com/foo'],
            'path starting with double slash' => ['https://example.com//evil.com', 'https://example.com//evil.com'],
            'percent-encoded path' => ['https://example.com/caf%C3%A9?q=a%20b', 'https://example.com/caf%C3%A9?q=a%20b'],
        ];
    }

    public function testEnforceSameOriginUsesCurrentHostWhenPortValidationIsDisabled(): void
    {
        $response = new RedirectResponse('https://user@example.com:1/foo');
        $response->setRequest(Request::create('https://example.com:2/baz/buzz'));
        $response->enforceSameOrigin('fallback', validatePort: false);

        $this->assertSame('https://example.com:1/foo', $response->getTargetUrl());
    }

    public function testEnforceSameOriginUsesCurrentHostWhenSchemeValidationIsDisabled(): void
    {
        $response = new RedirectResponse('http://user@example.com/foo');
        $response->setRequest(Request::create('https://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback', validateScheme: false);

        $this->assertSame('http://example.com/foo', $response->getTargetUrl());
    }

    public function testEnforceSameOriginWithIpv6Host(): void
    {
        $response = new RedirectResponse('https://user@[::1]:8000/foo');
        $response->setRequest(Request::create('https://[::1]:8000/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('https://[::1]:8000/foo', $response->getTargetUrl());
    }

    public function testEnforceSameOriginFallsBackForRelativeTarget(): void
    {
        $response = new RedirectResponse('/foo');
        $response->setRequest(Request::create('https://example.com/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('fallback', $response->getTargetUrl());
    }

    public function testEnforceSameOriginFallsBackWhenTargetCannotBeParsed(): void
    {
        $response = new RedirectResponse('https://example.test');
        $response->setTargetUrl('https://[invalid');
        $response->setRequest(Request::create('https://example.test/baz/buzz'));
        $response->enforceSameOrigin('fallback');

        $this->assertSame('fallback', $response->getTargetUrl());
    }

    public function testSettersGettersOnRequest(): void
    {
        $response = new RedirectResponse('foo.bar');
        $this->assertNull($response->getRequest());
        $this->assertNull($response->getSession());

        $request = Request::create('/', 'GET');
        $session = new Store('test', new NullSessionHandler);
        $response->setRequest($request);
        $response->setSession($session);
        $this->assertSame($request, $response->getRequest());
        $this->assertSame($session, $response->getSession());
    }

    public function testRedirectWithErrorsArrayConvertsToMessageBag(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $session = new Store('test', new NullSessionHandler);
        $response->setSession($session);
        $provider = ['foo' => 'bar'];
        $response->withErrors($provider);

        $this->assertContains('errors', $session->get('_flash.new', []));
        $errors = $session->get('errors');
        $this->assertInstanceOf(ViewErrorBag::class, $errors);
        $this->assertSame(['bar'], $errors->getBag('default')->get('foo'));
    }

    public function testMagicCall(): void
    {
        $response = new RedirectResponse('foo.bar');
        $response->setRequest(Request::create('/', 'GET', ['name' => 'Taylor', 'age' => 26]));
        $session = new Store('test', new NullSessionHandler);
        $response->setSession($session);
        $response->withFoo('bar');

        $this->assertSame('bar', $session->get('foo'));
        $this->assertContains('foo', $session->get('_flash.new', []));
    }

    public function testMagicCallException(): void
    {
        $this->expectExceptionObject(new BadMethodCallException('Call to undefined method Hypervel\Http\RedirectResponse::doesNotExist()'));

        $response = new RedirectResponse('foo.bar');
        $response->doesNotExist('bar');
    }
}
