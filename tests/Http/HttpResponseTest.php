<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\HttpResponseTest;

use BadMethodCallException;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cookie\Factory as CookieFactory;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\Support\Renderable;
use Hypervel\Cookie\CookieJar;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Session\NullSessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\MessageBag;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use TypeError;

use function array_map;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;

class HttpResponseTest extends TestCase
{
    use VerifiesDoubles;

    public function testConstructorInitializesHeadersWithoutDeprecation(): void
    {
        $deprecations = [];
        set_error_handler(function (int $severity, string $message) use (&$deprecations): bool {
            if ($severity === E_USER_DEPRECATED && str_contains($message, 'Directly setting property "headers"')) {
                $deprecations[] = $message;

                return true;
            }

            return false;
        });

        try {
            $response = new Response(['foo' => 'bar'], 201, ['X-Test' => 'value']);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('value', $response->headers->get('X-Test'));
        $this->assertSame('1.0', $response->getProtocolVersion());
        $this->assertSame(['foo' => 'bar'], $response->getOriginalContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('{"foo":"bar"}', $response->getContent());
    }

    public function testConstructorRetainsTheGivenHeaderBag(): void
    {
        $headers = new ResponseHeaderBag(['X-Test' => 'bag']);
        $headers->setCookie($cookie = new Cookie('name', 'value'));

        $response = new Response('content', 202, $headers);

        $this->assertSame($headers, $response->headers);
        $this->assertSame([$cookie], $response->headers->getCookies());
        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('bag', $response->headers->get('X-Test'));
        $this->assertSame('content', $response->getContent());
    }

    public function testJsonResponsesAreConvertedAndHeadersAreSet(): void
    {
        $response = new Response(new ArrayableStub);
        $this->assertSame('{"foo":"bar"}', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $response = new Response(new JsonableStub);
        $this->assertSame('foo', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $response = new Response(new ArrayableAndJsonableStub);
        $this->assertSame('{"foo":"bar"}', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $response = new Response;
        $response->setContent(['foo' => 'bar']);
        $this->assertSame('{"foo":"bar"}', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $response = new Response(new JsonSerializableStub);
        $this->assertSame('{"foo":"bar"}', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $response = new Response(new ArrayableStub);
        $this->assertSame('{"foo":"bar"}', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));

        $response->setContent('{"foo": "bar"}');
        $this->assertSame('{"foo": "bar"}', $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
    }

    public function testRenderablesAreRendered(): void
    {
        $renderable = new class implements Renderable {
            /**
             * Get the evaluated contents of the object.
             */
            public function render(): string
            {
                return 'foo';
            }
        };
        $response = new Response($renderable);
        $this->assertSame('foo', $response->getContent());
    }

    public function testHeader(): void
    {
        $response = new Response;
        $this->assertNull($response->headers->get('foo'));
        $response->header('foo', 'bar');
        $this->assertSame('bar', $response->headers->get('foo'));
        $response->header('foo', 'baz', false);
        $this->assertSame('bar', $response->headers->get('foo'));
        $response->header('foo', 'baz');
        $this->assertSame('baz', $response->headers->get('foo'));
    }

    public function testWithCookie(): void
    {
        $response = new Response;
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertSame($response, $response->withCookie(new Cookie('foo', 'bar')));
        $cookies = $response->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('foo', $cookies[0]->getName());
        $this->assertSame('bar', $cookies[0]->getValue());
    }

    public function testWithCookies(): void
    {
        $response = new Response;
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertSame($response, $response->withCookies([
            new Cookie('foo', 'bar'),
            new Cookie('baz', 'qux'),
        ]));
        $cookies = $response->headers->getCookies();
        $this->assertCount(2, $cookies);
        $this->assertSame('foo', $cookies[0]->getName());
        $this->assertSame('bar', $cookies[0]->getValue());
        $this->assertSame('baz', $cookies[1]->getName());
        $this->assertSame('qux', $cookies[1]->getValue());
    }

    public function testWithoutCookie(): void
    {
        $response = new Response;
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertSame($response, $response->withoutCookie(new Cookie('foo', 'bar')));
        $cookies = $response->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('foo', $cookies[0]->getName());

        Container::getInstance()->instance(CookieFactory::class, new CookieJar);

        $this->assertSame($response, $response->withoutCookie('foo'));
        $cookies = $response->headers->getCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('foo', $cookies[0]->getName());
        $this->assertTrue($cookies[0]->isCleared());
    }

    public function testWithoutCookies(): void
    {
        $response = new Response;
        $this->assertCount(0, $response->headers->getCookies());
        $this->assertSame($response, $response->withoutCookies([
            new Cookie('foo', 'bar'),
            new Cookie('baz', 'qux'),
        ]));
        $cookies = $response->headers->getCookies();
        $this->assertCount(2, $cookies);
        $this->assertSame('foo', $cookies[0]->getName());
        $this->assertSame('baz', $cookies[1]->getName());

        Container::getInstance()->instance(CookieFactory::class, new CookieJar);

        $response = (new Response)->withCookies([
            new Cookie('foo', 'bar', path: '/admin', domain: 'example.com'),
            new Cookie('baz', 'qux', path: '/admin', domain: 'example.com'),
        ]);
        $this->assertSame($response, $response->withoutCookies(['foo', 'baz'], '/admin', 'example.com'));
        $cookies = $response->headers->getCookies();
        $this->assertCount(2, $cookies);
        $this->assertSame(['foo', 'baz'], array_map(fn (Cookie $cookie): string => $cookie->getName(), $cookies));
        foreach ($cookies as $cookie) {
            $this->assertSame('/admin', $cookie->getPath());
            $this->assertSame('example.com', $cookie->getDomain());
            $this->assertTrue($cookie->isCleared());
        }
    }

    public function testResponseCookiesInheritRequestSecureState(): void
    {
        $cookie = Cookie::create('foo', 'bar');

        $response = new Response('foo');
        $response->headers->setCookie($cookie);

        $request = Request::create('/', 'GET');
        $response->prepare($request);

        $this->assertFalse($cookie->isSecure());

        $request = Request::create('https://localhost/', 'GET');
        $response->prepare($request);

        $this->assertTrue($cookie->isSecure());
    }

    public function testGetOriginalContent(): void
    {
        $arr = ['foo' => 'bar'];
        $response = new Response;
        $response->setContent($arr);
        $this->assertSame($arr, $response->getOriginalContent());
    }

    public function testGetOriginalContentRetrievesTheFirstOriginalContent(): void
    {
        $previousResponse = new Response(['foo' => 'bar']);
        $response = new Response($previousResponse);

        // ResponseHeaderBag initializes Date once, so re-stringifying this response is stable.
        $this->assertSame((string) $previousResponse, $response->getContent());
        $this->assertSame(['foo' => 'bar'], $response->getOriginalContent());
    }

    #[DataProvider('scalarContentProvider')]
    public function testScalarContentUsesLaravelWeakModeCoercion(mixed $original, string $content): void
    {
        $response = new Response($original);

        $this->assertSame($content, $response->getContent());
        $this->assertSame($original, $response->getOriginalContent());
    }

    /**
     * Provide scalar response content and its string representation.
     */
    public static function scalarContentProvider(): array
    {
        return [
            'integer' => [42, '42'],
            'float' => [0.1 + 0.2, '0.3'],
            'true' => [true, '1'],
            'false' => [false, ''],
            'null' => [null, ''],
        ];
    }

    public function testNonStringableContentIsRejected(): void
    {
        $this->expectException(TypeError::class);

        new Response(new class {});
    }

    public function testSetAndRetrieveStatusCode(): void
    {
        $response = new Response('foo');
        $response->setStatusCode(404);
        $this->assertSame(404, $response->getStatusCode());
    }

    public function testSetStatusCodeAndRetrieveStatusText(): void
    {
        $response = new Response('foo');
        $response->setStatusCode(404);
        $this->assertSame('Not Found', $response->statusText());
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
        $response->exceptInput('age');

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

    public function testWithHeaders(): void
    {
        $response = new Response(null, 200, ['foo' => 'bar']);
        $this->assertSame('bar', $response->headers->get('foo'));

        $response->withHeaders(['foo' => 'BAR', 'bar' => 'baz']);
        $this->assertSame('BAR', $response->headers->get('foo'));
        $this->assertSame('baz', $response->headers->get('bar'));

        $responseMessageBag = new ResponseHeaderBag(['bar' => 'BAZ', 'titi' => 'toto']);
        $response->withHeaders($responseMessageBag);
        $this->assertSame('BAZ', $response->headers->get('bar'));
        $this->assertSame('toto', $response->headers->get('titi'));

        $headerBag = new HeaderBag(['bar' => 'BAAA', 'titi' => 'TATA', '123' => 'numeric']);
        $response->withHeaders($headerBag);
        $this->assertSame('BAAA', $response->headers->get('bar'));
        $this->assertSame('TATA', $response->headers->get('titi'));
        $this->assertSame('numeric', $response->headers->get('123'));

        $response->withHeaders(['456' => 'direct']);
        $this->assertSame('direct', $response->headers->get('456'));
    }

    public function testWithoutHeader(): void
    {
        $response = new Response(null, 200, ['foo' => 'bar', 'baz' => 'qux', 'zal' => 'ter']);
        $this->assertSame('bar', $response->headers->get('foo'));
        $this->assertSame('qux', $response->headers->get('baz'));
        $this->assertSame('ter', $response->headers->get('zal'));

        // Test removing single header
        $result = $response->withoutHeader('foo');
        $this->assertSame($response, $result);
        $this->assertNull($response->headers->get('foo'));
        $this->assertSame('qux', $response->headers->get('baz'));
        $this->assertSame('ter', $response->headers->get('zal'));

        // Test removing multiple headers at once
        $response->withoutHeader(['baz', 'zal']);
        $this->assertNull($response->headers->get('baz'));
        $this->assertNull($response->headers->get('zal'));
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

    public function testHttpResponseExceptionAcceptsPreviousExceptionWithStringCode(): void
    {
        $previous = new class('Connection lost') extends RuntimeException {
            protected $code = 'HY000';
        };

        $exception = new HttpResponseException(new Response, $previous);

        $this->assertSame(0, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
    }
}

class ArrayableStub implements Arrayable
{
    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        return ['foo' => 'bar'];
    }
}

class ArrayableAndJsonableStub implements Arrayable, Jsonable
{
    /**
     * Convert the object to its JSON representation.
     */
    public function toJson(int $options = 0): string
    {
        return '{"foo":"bar"}';
    }

    /**
     * Get the instance as an array.
     */
    public function toArray(): array
    {
        return [];
    }
}

class JsonableStub implements Jsonable
{
    /**
     * Convert the object to its JSON representation.
     */
    public function toJson(int $options = 0): string
    {
        return 'foo';
    }
}

class JsonSerializableStub implements JsonSerializable
{
    /**
     * Specify data which should be serialized to JSON.
     */
    public function jsonSerialize(): array
    {
        return ['foo' => 'bar'];
    }
}
