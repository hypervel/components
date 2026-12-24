<?php

declare(strict_types=1);

namespace Hypervel\Tests\Routing\RoutingUrlGeneratorTest;

use ErrorException;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Routing\UrlRoutable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Routing\EncodedParameter;
use Hypervel\Routing\Exceptions\UrlGenerationException;
use Hypervel\Routing\Route;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Tests\Routing\Fixtures\CategoryBackedEnum;
use Hypervel\Tests\Routing\Fixtures\CategoryEnum;
use Hypervel\Tests\Routing\Fixtures\RouteDomainEnum;
use Hypervel\Tests\Routing\Fixtures\RouteNameEnum;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClassConstant;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

use function array_replace;
use function array_slice;
use function explode;
use function hash_hmac;
use function Hypervel\Coroutine\parallel;
use function ini_get;
use function parse_str;
use function parse_url;
use function rawurldecode;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_repeat;
use function str_replace;
use function urldecode;
use function usleep;

class RoutingUrlGeneratorTest extends TestCase
{
    public function testBasicGeneration(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $this->assertSame('http://www.foo.com/foo/bar', $url->to('foo/bar'));
        $this->assertSame('https://www.foo.com/foo/bar', $url->to('foo/bar', [], true));
        $this->assertSame('https://www.foo.com/foo/bar/baz/boom', $url->to('foo/bar', ['baz', 'boom'], true));
        $this->assertSame('https://www.foo.com/foo/bar/baz?foo=bar', $url->to('foo/bar?foo=bar', ['baz'], true));

        // Test HTTPS request URL generation...
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $this->assertSame('https://www.foo.com/foo/bar', $url->to('foo/bar'));
    }

    public function testCurrentUrlWithLeadingSlashesInPath(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com//bar.com/baz')
        );

        $this->assertSame('http://www.foo.com/bar.com/baz', $url->current());
    }

    public function testCachedOriginFollowsRequestReplacementAndExplicitReset(): void
    {
        $request = Request::create('http://first.example/');
        RequestContext::set($request);
        $url = new UrlGenerator(new RouteCollection, $request);
        $this->assertSame('http://first.example/path', $url->to('path'));

        $replacement = Request::create('https://second.example/');
        RequestContext::set($replacement);
        $this->assertSame('https://second.example/path', $url->to('path'));

        $replacement->headers->set('Host', 'third.example');
        $replacement->server->set('HTTPS', 'off');
        $url->setRequest($replacement);
        $this->assertSame('http://third.example/path', $url->to('path'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testGeneratorsWithoutACurrentRequestKeepTheirOwnOrigins(bool $cloneFirst): void
    {
        $first = new UrlGenerator(new RouteCollection, Request::create('http://first.example/'));
        $second = $first->withKeyResolver(static fn (): string => 'key');
        $second->setRequest(Request::create('https://second.example/'));

        if ($cloneFirst) {
            $this->assertSame('https://second.example/path', $second->to('path'));
        }

        $this->assertSame('http://first.example/path', $first->to('path'));
        $this->assertSame('https://second.example/path', $second->to('path'));
        $this->assertSame('http://first.example/path', $first->to('path'));

        $contextKey = (new ReflectionClassConstant(RequestContext::class, 'VALUES_CONTEXT_KEY'))->getValue();
        $this->assertFalse(CoroutineContext::has($contextKey));
    }

    public function testCustomRequestDoesNotShareTheCurrentRequestsOrigin(): void
    {
        $request = Request::create('https://current.example/');
        RequestContext::set($request);
        $url = new UrlGenerator(new RouteCollection, $request);
        $custom = new class(new RouteCollection, Request::create('http://custom.example/')) extends UrlGenerator {
            public function getRequest(): Request
            {
                return $this->request;
            }
        };

        $this->assertSame('https://current.example/path', $url->to('path'));
        $this->assertSame('http://custom.example/path', $custom->to('path'));
        $this->assertSame('https://current.example/path', $url->to('path'));
    }

    public function testCopiedContextDoesNotReuseAnotherRequestsCachedOrigin(): void
    {
        $request = Request::create('http://parent.example/');
        RequestContext::set($request);
        $url = new UrlGenerator(new RouteCollection, $request);
        $this->assertSame('http://parent.example/path', $url->to('path'));
        $generate = function (string $origin) use ($url): string {
            RequestContext::set(Request::create($origin));
            $this->assertSame($origin . '/path', $url->to('path'));
            usleep(5000);

            return $url->to('path');
        };

        $this->assertSame(['https://first.example/path', 'http://second.example/path'], parallel([
            fn (): string => $generate('https://first.example'),
            fn (): string => $generate('http://second.example'),
        ], copyContext: true));
        $this->assertSame('http://parent.example/path', $url->to('path'));
    }

    public function testForcedSchemeDoesNotEnterAnotherGeneratorsRequestCache(): void
    {
        $request = Request::create('http://example.com/');
        RequestContext::set($request);
        $first = new UrlGenerator(new RouteCollection, $request);
        $second = new UrlGenerator(new RouteCollection, $request);
        $first->forceScheme('https');

        $this->assertSame('https://example.com/path', $first->to('path'));
        $this->assertSame('http://example.com/path', $second->to('path'));
        $first->forceScheme(null);
        $this->assertSame('http://example.com/path', $first->to('path'));
    }

    public function testQueryGeneration(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $this->assertSame('http://www.foo.com/foo/bar', $url->query('foo/bar'));
        $this->assertSame('http://www.foo.com/foo/bar?0=foo', $url->query('foo/bar', ['foo']));
        $this->assertSame('http://www.foo.com/foo/bar?baz=boom', $url->query('foo/bar', ['baz' => 'boom']));
        $this->assertSame('http://www.foo.com/foo/bar?baz=zee&zal=bee', $url->query('foo/bar?baz=boom&zal=bee', ['baz' => 'zee']));
        $this->assertSame('http://www.foo.com/foo/bar?zal=bee', $url->query('foo/bar?baz=boom&zal=bee', ['baz' => null]));
        $this->assertSame('http://www.foo.com/foo/bar?baz=boom', $url->query('foo/bar?baz=boom', ['nonexist' => null]));
        $this->assertSame('http://www.foo.com/foo/bar', $url->query('foo/bar?baz=boom', ['baz' => null]));
        $this->assertSame('https://www.foo.com/foo/bar/baz?foo=bar&zal=bee', $url->query('foo/bar?foo=bar', ['zal' => 'bee'], ['baz'], true));
        $this->assertSame('http://www.foo.com/foo/bar?baz[0]=boom&baz[1]=bam&baz[2]=bim', urldecode($url->query('foo/bar', ['baz' => ['boom', 'bam', 'bim']])));
    }

    public function testAssetGeneration(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/index.php/')
        );

        $this->assertSame('http://www.foo.com/foo/bar', $url->asset('foo/bar'));
        $this->assertSame('https://www.foo.com/foo/bar', $url->asset('foo/bar', true));

        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/index.php/'),
            '/'
        );

        $this->assertSame('/foo/bar', $url->asset('foo/bar'));
        $this->assertSame('/foo/bar', $url->asset('foo/bar', true));
    }

    public function testBasicGenerationWithHostFormatting(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], '/named-route', ['as' => 'plain']);
        $routes->add($route);

        $url->formatHostUsing(function ($host) {
            return str_replace('foo.com', 'foo.org', $host);
        });

        $this->assertSame('http://www.foo.org/foo/bar', $url->to('foo/bar'));
        $this->assertSame('/named-route', $url->route('plain', [], false));
    }

    public function testBasicGenerationWithRequestBaseUrlWithSubfolder(): void
    {
        $request = Request::create('http://www.foo.com/subfolder/foo/bar/subfolder/');

        $request->server->set('SCRIPT_FILENAME', '/var/www/laravel-project/public/subfolder/index.php');
        $request->server->set('PHP_SELF', '/subfolder/index.php');

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request
        );

        $route = new Route(['GET'], 'foo/bar/subfolder', ['as' => 'foobar']);
        $routes->add($route);

        $this->assertSame('/subfolder', $request->getBaseUrl());
        $this->assertSame('/foo/bar/subfolder', $url->route('foobar', [], false));
    }

    public function testBasicGenerationWithRequestBaseUrlWithSubfolderAndFileSuffix(): void
    {
        $request = Request::create('http://www.foo.com/subfolder/index.php');

        $request->server->set('SCRIPT_FILENAME', '/var/www/laravel-project/public/subfolder/index.php');
        $request->server->set('PHP_SELF', '/subfolder/index.php');

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request
        );

        $route = new Route(['GET'], 'foo/bar/subfolder', ['as' => 'foobar']);
        $routes->add($route);

        $this->assertSame('/subfolder', $request->getBasePath());
        $this->assertSame('/subfolder/index.php', $request->getBaseUrl());
        $this->assertSame('/foo/bar/subfolder', $url->route('foobar', [], false));
    }

    public function testBasicGenerationWithRequestBaseUrlWithFileSuffix(): void
    {
        $request = Request::create('http://www.foo.com/other.php');

        $request->server->set('SCRIPT_FILENAME', '/var/www/laravel-project/public/other.php');
        $request->server->set('PHP_SELF', '/other.php');

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request
        );

        $route = new Route(['GET'], 'foo/bar/subfolder', ['as' => 'foobar']);
        $routes->add($route);

        $this->assertSame('', $request->getBasePath());
        $this->assertSame('/other.php', $request->getBaseUrl());
        $this->assertSame('/foo/bar/subfolder', $url->route('foobar', [], false));
    }

    public function testRelativeRouteGenerationTreatsRequestBaseUrlAsLiteral(): void
    {
        $request = Request::create('http://www.foo.com/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_PREFIX' => '/c++',
        ]);

        RequestContext::set($request);
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_PREFIX);

        try {
            $url = new UrlGenerator(
                $routes = new RouteCollection,
                $request
            );

            $routes->add(new Route(['GET'], 'foo/bar', ['as' => 'foobar']));

            $this->assertSame('/c++', $request->getBaseUrl());
            $this->assertSame('/foo/bar', $url->route('foobar', [], false));
        } finally {
            Request::setTrustedProxies([], -1);
        }
    }

    #[DataProvider('requestBaseUrlWithSpecialCharactersProvider')]
    public function testRelativeRouteGenerationStripsRequestBaseUrlWithSpecialCharacters(string $directory): void
    {
        $request = Request::create("http://www.foo.com/{$directory}/index.php");

        $request->server->set('SCRIPT_FILENAME', "/var/www/hypervel-project/public/{$directory}/index.php");
        $request->server->set('PHP_SELF', "/{$directory}/index.php");

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request
        );

        $routes->add(new Route(['GET'], 'foo', ['as' => 'foo']));

        $this->assertSame("/{$directory}/index.php", $request->getBaseUrl());
        $this->assertSame('/foo', $url->route('foo', [], false));
    }

    /**
     * Provide request base URLs containing special characters.
     */
    public static function requestBaseUrlWithSpecialCharactersProvider(): array
    {
        return [
            'encoded characters' => ['app(v2)'],
            'regex metacharacters' => ['a+b'],
        ];
    }

    public function testBasicGenerationWithPathFormatting(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], '/named-route', ['as' => 'plain']);
        $routes->add($route);

        $url->formatPathUsing(function ($path) {
            return '/something' . $path;
        });

        $this->assertSame('http://www.foo.com/something/foo/bar', $url->to('foo/bar'));
        $this->assertSame('/something/named-route', $url->route('plain', [], false));
    }

    public function testUrlFormattersShouldReceiveTargetRoute(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://abc.com/')
        );

        $namedRoute = new Route(['GET'], '/bar', ['as' => 'plain', 'root' => 'bar.com', 'path' => 'foo']);
        $routes->add($namedRoute);

        $url->formatHostUsing(function ($root, $route) {
            return $route ? 'http://' . $route->getAction('root') : $root;
        });

        $url->formatPathUsing(function ($path, $route) {
            return $route ? '/' . $route->getAction('path') : $path;
        });

        $this->assertSame('http://abc.com/foo/bar', $url->to('foo/bar'));
        $this->assertSame('http://bar.com/foo', $url->route('plain'));
    }

    public function testBasicRouteGeneration(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        // Empty Named Route
        $route = new Route(['GET'], '/', ['as' => 'plain']);
        $routes->add($route);

        // Named Routes
        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo']);
        $routes->add($route);

        // Parameters...
        $route = new Route(['GET'], 'foo/bar/{baz}/breeze/{boom}', ['as' => 'bar']);
        $routes->add($route);

        // Single Parameter...
        $route = new Route(['GET'], 'foo/bar/{baz}', ['as' => 'foobar']);
        $routes->add($route);

        // Optional parameter
        $route = new Route(['GET'], 'foo/bar/{baz?}', ['as' => 'optional']);
        $routes->add($route);

        // HTTPS...
        $route = new Route(['GET'], 'foo/baz', ['as' => 'baz', 'https']);
        $routes->add($route);

        // Controller Route Route
        $route = new Route(['GET'], 'foo/bam', ['controller' => 'foo@bar']);
        $routes->add($route);

        // Non ASCII routes
        $route = new Route(['GET'], 'foo/bar/åαф/{baz}', ['as' => 'foobarbaz']);
        $routes->add($route);

        // Fragments
        $route = new Route(['GET'], 'foo/bar#derp', ['as' => 'fragment']);
        $routes->add($route);

        // Invoke action
        $route = new Route(['GET'], 'foo/invoke', ['controller' => 'InvokableActionStub']);
        $routes->add($route);

        // With Default Parameter
        $url->defaults(['locale' => 'en']);
        $route = new Route(['GET'], 'foo', ['as' => 'defaults', 'domain' => '{locale}.example.com', function () {
        }]);
        $routes->add($route);

        // With backed enum name and domain
        $route = (new Route(['GET'], 'backed-enum', ['as' => 'prefixed.']))->name(RouteNameEnum::UserIndex)->domain(RouteDomainEnum::DashboardDomain);
        $routes->add($route);

        $this->assertSame('/', $url->route('plain', [], false));
        $this->assertSame('/?foo=bar', $url->route('plain', ['foo' => 'bar'], false));
        $this->assertSame('http://www.foo.com/foo/bar', $url->route('foo'));
        $this->assertSame('/foo/bar', $url->route('foo', [], false));
        $this->assertSame('/foo/bar?foo=bar', $url->route('foo', ['foo' => 'bar'], false));
        $this->assertSame('http://www.foo.com/foo/bar/taylor/breeze/otwell?fly=wall', $url->route('bar', ['taylor', 'otwell', 'fly' => 'wall']));
        $this->assertSame('http://www.foo.com/foo/bar/otwell/breeze/taylor?fly=wall', $url->route('bar', ['boom' => 'taylor', 'baz' => 'otwell', 'fly' => 'wall']));
        $this->assertSame('http://www.foo.com/foo/bar/0', $url->route('foobar', 0));
        $this->assertSame('http://www.foo.com/foo/bar/2', $url->route('foobar', 2));
        $this->assertSame('http://www.foo.com/foo/bar/taylor', $url->route('foobar', 'taylor'));
        $this->assertSame('/foo/bar/taylor/breeze/otwell?fly=wall', $url->route('bar', ['taylor', 'otwell', 'fly' => 'wall'], false));
        $this->assertSame('https://www.foo.com/foo/baz', $url->route('baz'));
        $this->assertSame('http://www.foo.com/foo/bam', $url->action('foo@bar'));
        $this->assertSame('http://www.foo.com/foo/bam', $url->action(['foo', 'bar']));
        $this->assertSame('http://www.foo.com/foo/invoke', $url->action('InvokableActionStub'));
        $this->assertSame('http://www.foo.com/foo/bar/taylor/breeze/otwell?wall&woz', $url->route('bar', ['wall', 'woz', 'boom' => 'otwell', 'baz' => 'taylor']));
        $this->assertSame('http://www.foo.com/foo/bar/taylor/breeze/otwell?wall&woz', $url->route('bar', ['taylor', 'otwell', 'wall', 'woz']));
        $this->assertSame('http://www.foo.com/foo/bar', $url->route('optional'));
        $this->assertSame('http://www.foo.com/foo/bar', $url->route('optional', ['baz' => null]));
        $this->assertSame('http://www.foo.com/foo/bar', $url->route('optional', ['baz' => '']));
        $this->assertSame('http://www.foo.com/foo/bar/0', $url->route('optional', ['baz' => 0]));
        $this->assertSame('http://www.foo.com/foo/bar/taylor', $url->route('optional', 'taylor'));
        $this->assertSame('http://www.foo.com/foo/bar/taylor', $url->route('optional', ['taylor']));
        $this->assertSame('http://www.foo.com/foo/bar/taylor?breeze', $url->route('optional', ['taylor', 'breeze']));
        $this->assertSame('http://www.foo.com/foo/bar/taylor?wall=woz', $url->route('optional', ['wall' => 'woz', 'taylor']));
        $this->assertSame('http://www.foo.com/foo/bar/taylor?wall=woz&breeze', $url->route('optional', ['wall' => 'woz', 'breeze', 'baz' => 'taylor']));
        $this->assertSame('http://www.foo.com/foo/bar?wall=woz', $url->route('optional', ['wall' => 'woz']));
        $this->assertSame('http://www.foo.com/foo/bar/%C3%A5%CE%B1%D1%84/%C3%A5%CE%B1%D1%84', $url->route('foobarbaz', ['baz' => 'åαф']));
        $this->assertSame('/foo/bar#derp', $url->route('fragment', [], false));
        $this->assertSame('/foo/bar?foo=bar#derp', $url->route('fragment', ['foo' => 'bar'], false));
        $this->assertSame('/foo/bar?baz=%C3%A5%CE%B1%D1%84#derp', $url->route('fragment', ['baz' => 'åαф'], false));
        $this->assertSame('http://en.example.com/foo', $url->route('defaults'));
        $this->assertSame('http://dashboard.myapp.com/backed-enum', $url->route('prefixed.users.index'));
    }

    public function testFluentRouteNameDefinitions(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        // Named Routes
        $route = new Route(['GET'], 'foo/bar', []);
        $route->name('foo');
        $routes->add($route);
        $routes->refreshNameLookups();

        $this->assertSame('http://www.foo.com/foo/bar', $url->route('foo'));
    }

    public function testControllerRoutesWithADefaultNamespace(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->setRootControllerNamespace('namespace');

        // Controller Route Route
        $route = new Route(['GET'], 'foo/bar', ['controller' => 'namespace\foo@bar']);
        $routes->add($route);

        $route = new Route(['GET'], 'something/else', ['controller' => 'something\foo@bar']);
        $routes->add($route);

        $route = new Route(['GET'], 'foo/invoke', ['controller' => 'namespace\InvokableActionStub']);
        $routes->add($route);

        $this->assertSame('http://www.foo.com/foo/bar', $url->action('foo@bar'));
        $this->assertSame('http://www.foo.com/something/else', $url->action('\something\foo@bar'));
        $this->assertSame('http://www.foo.com/foo/invoke', $url->action('InvokableActionStub'));
    }

    public function testControllerRoutesOutsideOfDefaultNamespace(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->setRootControllerNamespace('namespace');

        $route = new Route(['GET'], 'root/namespace', ['controller' => '\root\namespace@foo']);
        $routes->add($route);

        $route = new Route(['GET'], 'invokable/namespace', ['controller' => '\root\namespace\InvokableActionStub']);
        $routes->add($route);

        $this->assertSame('http://www.foo.com/root/namespace', $url->action('\root\namespace@foo'));
        $this->assertSame('http://www.foo.com/invokable/namespace', $url->action('\root\namespace\InvokableActionStub'));
    }

    public function testRoutableInterfaceRouting(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/{bar}', ['as' => 'routable']);
        $routes->add($route);

        $model = new RoutableInterfaceStub;
        $model->key = 'routable';

        $this->assertSame('/foo/routable', $url->route('routable', [$model], false));
    }

    public function testRoutableInterfaceRoutingWithCustomBindingField(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/{bar:slug}', ['as' => 'routable']);
        $routes->add($route);

        $model = new RoutableInterfaceStub;
        $model->key = 'routable';

        $this->assertSame('/foo/test-slug', $url->route('routable', ['bar' => $model], false));
        $this->assertSame('/foo/test-slug', $url->route('routable', [$model], false));
    }

    public function testRoutableInterfaceRoutingAsQueryString(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo', ['as' => 'query-string']);
        $routes->add($route);

        $model = new RoutableInterfaceStub;
        $model->key = 'routable';

        $this->assertSame('/foo?routable', $url->route('query-string', $model, false));
        $this->assertSame('/foo?routable', $url->route('query-string', [$model], false));
        $this->assertSame('/foo?foo=routable', $url->route('query-string', ['foo' => $model], false));

        $routes->add(new Route('GET', 'posts/{post:slug}', ['as' => 'posts.show']));
        $this->assertSame('/posts/test-slug?routable', $url->route('posts.show', [$model, $model], false));
    }

    public function testRoutableInterfaceRoutingWithSeparateBindingFieldOnlyForSecondParameter(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/{bar}/{baz:slug}', ['as' => 'routable']);
        $routes->add($route);

        $model1 = new RoutableInterfaceStub;
        $model1->key = 'routable-1';

        $model2 = new RoutableInterfaceStub;
        $model2->key = 'routable-2';

        $this->assertSame('/foo/routable-1/test-slug', $url->route('routable', ['bar' => $model1, 'baz' => $model2], false));
        $this->assertSame('/foo/routable-1/test-slug', $url->route('routable', [$model1, $model2], false));
    }

    public function testRoutableInterfaceRoutingWithSingleParameter(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/{bar}', ['as' => 'routable']);
        $routes->add($route);

        $model = new RoutableInterfaceStub;
        $model->key = 'routable';

        $this->assertSame('/foo/routable', $url->route('routable', $model, false));
    }

    public function testUrlParameterForwardingAcceptsRoutableInstances(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/{bar}', [
            'as' => 'routable-forwarding',
            'controller' => 'RoutableActionStub@show',
        ]);
        $routes->add($route);

        $model = new RoutableInterfaceStub;
        $model->key = 'routable';

        $this->assertSame('http://www.foo.com/foo/routable', $url->to('foo', $model));
        $this->assertSame('http://www.foo.com/foo/routable?filter=active', $url->query('foo', ['filter' => 'active'], $model));
        $this->assertSame('https://www.foo.com/foo/routable', $url->secure('foo', $model));
        $this->assertSame('http://www.foo.com/foo/routable', $url->action('RoutableActionStub@show', $model));

        $url->setKeyResolver(fn () => 'secret');

        $request = Request::create($url->temporarySignedRoute('routable-forwarding', 60, $model));

        $this->assertSame('/foo/routable', $request->getPathInfo());
        $this->assertNotNull($request->query('expires'));
    }

    public function testRoutesMaintainRequestScheme(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        // Named Routes
        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo']);
        $routes->add($route);

        $this->assertSame('https://www.foo.com/foo/bar', $url->route('foo'));
    }

    public function testHttpOnlyRoutes(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        // Named Routes
        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo', 'http']);
        $routes->add($route);

        $this->assertSame('http://www.foo.com/foo/bar', $url->route('foo'));
    }

    public function testRoutesWithDomains(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo', 'domain' => 'sub.foo.com']);
        $routes->add($route);

        // Wildcards & Domains...
        $route = new Route(['GET'], 'foo/bar/{baz}', ['as' => 'bar', 'domain' => 'sub.{foo}.com']);
        $routes->add($route);

        $this->assertSame('http://sub.foo.com/foo/bar', $url->route('foo'));
        $this->assertSame('http://sub.taylor.com/foo/bar/otwell', $url->route('bar', ['taylor', 'otwell']));
        $this->assertSame('/foo/bar/otwell', $url->route('bar', ['taylor', 'otwell'], false));
    }

    public function testRoutesWithDomainsAndPorts(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com:8080/')
        );

        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo', 'domain' => 'sub.foo.com']);
        $routes->add($route);

        // Wildcards & Domains...
        $route = new Route(['GET'], 'foo/bar/{baz}', ['as' => 'bar', 'domain' => 'sub.{foo}.com']);
        $routes->add($route);

        $this->assertSame('http://sub.foo.com:8080/foo/bar', $url->route('foo'));
        $this->assertSame('http://sub.taylor.com:8080/foo/bar/otwell', $url->route('bar', ['taylor', 'otwell']));
    }

    public function testRoutesWithDomainsStripsProtocols(): void
    {
        // http:// Route
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo', 'domain' => 'http://sub.foo.com']);
        $routes->add($route);

        $this->assertSame('http://sub.foo.com/foo/bar', $url->route('foo'));

        // https:// Route
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo', 'domain' => 'https://sub.foo.com']);
        $routes->add($route);

        $this->assertSame('https://sub.foo.com/foo/bar', $url->route('foo'));
    }

    public function testHttpsRoutesWithDomains(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://foo.com/')
        );

        // When on HTTPS, no need to specify 443
        $route = new Route(['GET'], 'foo/bar', ['as' => 'baz', 'domain' => 'sub.foo.com']);
        $routes->add($route);

        $this->assertSame('https://sub.foo.com/foo/bar', $url->route('baz'));
    }

    public function testRoutesWithDomainsThroughProxy(): void
    {
        $request = Request::create('http://www.foo.com/', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PORT' => '80']);
        RequestContext::set($request);
        Request::setTrustedProxies(['10.0.0.1'], SymfonyRequest::HEADER_X_FORWARDED_FOR | SymfonyRequest::HEADER_X_FORWARDED_HOST | SymfonyRequest::HEADER_X_FORWARDED_PORT | SymfonyRequest::HEADER_X_FORWARDED_PROTO);

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request
        );

        $route = new Route(['GET'], 'foo/bar', ['as' => 'foo', 'domain' => 'sub.foo.com']);
        $routes->add($route);

        $this->assertSame('http://sub.foo.com/foo/bar', $url->route('foo'));
    }

    #[DataProvider('providerRouteParameters')]
    public function testUrlGenerationForControllersRequiresPassingOfRequiredParameters($parameters): void
    {
        $this->expectException(UrlGenerationException::class);

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com:8080/')
        );

        $route = new Route(['GET'], 'foo/{one}/{two?}/{three?}', ['as' => 'foo', function () {
        }]);
        $routes->add($route);

        $this->assertSame('http://www.foo.com:8080/foo?test=123', $url->route('foo', $parameters));
    }

    /**
     * Provide route parameters with and without empty optional values.
     */
    public static function providerRouteParameters()
    {
        return [
            [['test' => 123]],
            [['one' => null, 'test' => 123]],
            [['one' => '', 'test' => 123]],
        ];
    }

    #[DataProvider('provideParametersAndExpectedMeaningfulExceptionMessages')]
    public function testUrlGenerationThrowsExceptionForMissingParametersWithMeaningfulMessage(array $parameters, string $expectedMeaningfulExceptionMessage): void
    {
        $this->expectExceptionObject(new UrlGenerationException($expectedMeaningfulExceptionMessage));

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com:8080/')
        );

        $route = new Route(['GET'], 'foo/{one}/{two}/{three}/{four?}', ['as' => 'foo', function (): void {
        }]);
        $routes->add($route);

        $url->route('foo', $parameters);
    }

    /**
     * Provide missing route parameters and their expected exception messages.
     */
    public static function provideParametersAndExpectedMeaningfulExceptionMessages(): array
    {
        return [
            'Missing parameters "one", "two" and "three"' => [
                [],
                'Missing required parameters for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameters: one, two, three].',
            ],
            'Missing parameters "two" and "three"' => [
                ['one' => '123'],
                'Missing required parameters for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameters: two, three].',
            ],
            'Missing parameters "one" and "three"' => [
                ['two' => '123'],
                'Missing required parameters for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameters: one, three].',
            ],
            'Missing parameters "one" and "two"' => [
                ['three' => '123'],
                'Missing required parameters for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameters: one, two].',
            ],
            'Missing parameter "three"' => [
                ['one' => '123', 'two' => '123'],
                'Missing required parameter for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameter: three].',
            ],
            'Missing parameter "two"' => [
                ['one' => '123', 'three' => '123'],
                'Missing required parameter for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameter: two].',
            ],
            'Missing parameter "one"' => [
                ['two' => '123', 'three' => '123'],
                'Missing required parameter for [Route: foo] [URI: foo/{one}/{two}/{three}/{four?}] [Missing parameter: one].',
            ],
        ];
    }

    public function testSetAssetUrl(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/'),
            'https://assets.example.com'
        );

        $url->useOrigin('https://www.bar.com');
        $this->assertSame('http://www.bar.com/foo/bar', $url->to('foo/bar'));
        $this->assertSame('https://assets.example.com/foo/bar', $url->asset('foo/bar'));

        $url->useAssetOrigin('https://www.foo.com');
        $this->assertNotSame('https://www.foo.com/foo/bar', $url->to('foo/bar'));
        $this->assertSame('https://www.foo.com/foo/bar', $url->asset('foo/bar'));
        $this->assertSame('https://www.foo.com/foo/bar', $url->asset('foo/bar', true));
        $this->assertSame('https://www.foo.com/foo/bar', $url->asset('foo/bar', false));

        $url->useAssetOrigin(null);
        $this->assertSame('https://assets.example.com/foo/bar', $url->asset('foo/bar'));
    }

    #[TestWith([null, null, 'https://assets.example.com/app.js'])]
    #[TestWith(['', '', 'https://request.example.com/app.js'])]
    #[TestWith(['https://tenant-assets.example.com/', 'https://tenant-assets.example.com', 'https://tenant-assets.example.com/app.js'])]
    public function testForcedAssetOriginCanBeRestored(?string $origin, ?string $expectedOrigin, string $expectedUrl): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/'),
            'https://assets.example.com'
        );

        $this->assertNull($url->getForcedAssetOrigin());

        $url->useAssetOrigin($origin);
        $previous = $url->getForcedAssetOrigin();

        $this->assertSame($expectedOrigin, $previous);

        $url->useAssetOrigin('https://temporary.example.com');
        $this->assertSame('https://temporary.example.com/app.js', $url->asset('app.js'));

        $url->useAssetOrigin($previous);

        $this->assertSame($expectedOrigin, $url->getForcedAssetOrigin());
        $this->assertSame($expectedUrl, $url->asset('app.js'));
    }

    // REMOVED: forceRootUrl() is a deprecated alias; useOrigin() is the
    // request-isolated URL-origin API.
    public function testUseOrigin(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->useOrigin('https://www.bar.com');
        $this->assertSame('http://www.bar.com/foo/bar', $url->to('foo/bar'));

        // Ensure trailing slash is trimmed from root URL as UrlGenerator already handles this
        $url->useOrigin('http://www.foo.com/');
        $this->assertSame('http://www.foo.com/bar', $url->to('/bar'));

        // Route Based...
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->forceScheme('https');
        $route = new Route(['GET'], '/foo', ['as' => 'plain']);
        $routes->add($route);

        $this->assertSame('https://www.foo.com/foo', $url->route('plain'));

        $url->useOrigin('https://www.bar.com');
        $this->assertSame('https://www.bar.com/foo', $url->route('plain'));
    }

    #[TestWith([null, null, 'https://second.example.com/path'])]
    #[TestWith(['', '', 'https://second.example.com/path'])]
    #[TestWith(['https://tenant.example.com/base/', 'https://tenant.example.com/base', 'https://tenant.example.com/base/path'])]
    public function testForcedOriginCanBeRestored(?string $origin, ?string $expectedOrigin, string $expectedUrl): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $resolvedOrigin = 'https://first.example.com';
        $resolverCalls = 0;
        $url->resolveOriginUsing(function () use (&$resolvedOrigin, &$resolverCalls): string {
            ++$resolverCalls;

            return $resolvedOrigin;
        });

        $this->assertNull($url->getForcedOrigin());

        $url->useOrigin($origin);
        $previous = $url->getForcedOrigin();

        $this->assertSame($expectedOrigin, $previous);
        $this->assertSame(0, $resolverCalls);

        $url->useOrigin('https://temporary.example.com');
        $this->assertSame('https://temporary.example.com/path', $url->to('path'));

        $url->useOrigin($previous);
        $resolvedOrigin = 'https://second.example.com';

        $this->assertSame($expectedOrigin, $url->getForcedOrigin());
        $this->assertSame($expectedUrl, $url->to('path'));
    }

    public function testOriginResolverIsEvaluatedForEachEligibleUrl(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $origin = 'https://first.example.com/';
        $url->resolveOriginUsing(function () use (&$origin): string {
            return $origin;
        });

        $this->assertSame('https://first.example.com/foo', $url->to('foo'));

        $origin = 'https://second.example.com';

        $this->assertSame('https://second.example.com/foo', $url->to('foo'));
    }

    public function testNullAndEmptyResolvedOriginsFallBackToRequest(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $url->resolveOriginUsing(fn () => null);
        $this->assertSame('https://request.example.com/foo', $url->to('foo'));

        $url->resolveOriginUsing(fn () => '');
        $this->assertSame('https://request.example.com/foo', $url->to('foo'));
    }

    public function testExplicitOriginTakesPrecedenceOverResolver(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $resolverCalls = 0;
        $url->resolveOriginUsing(function () use (&$resolverCalls): string {
            ++$resolverCalls;

            return 'https://resolved.example.com';
        });
        $url->useOrigin('https://explicit.example.com');

        $this->assertSame('https://explicit.example.com/foo', $url->to('foo'));
        $this->assertSame(0, $resolverCalls);
    }

    public function testEmptyExplicitOriginAllowsResolverToRun(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $url->resolveOriginUsing(fn () => 'https://resolved.example.com');
        $url->useOrigin('');

        $this->assertSame('https://resolved.example.com/foo', $url->to('foo'));
    }

    public function testDeclaredRouteDomainTakesPrecedenceOverOriginResolver(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $resolverCalls = 0;
        $url->resolveOriginUsing(function () use (&$resolverCalls): string {
            ++$resolverCalls;

            return 'https://resolved.example.com';
        });

        $routes->add(new Route(['GET'], 'dashboard', [
            'as' => 'dashboard',
            'domain' => 'account.example.com',
            fn () => '',
        ]));

        $this->assertSame('https://account.example.com/dashboard', $url->route('dashboard'));
        $this->assertSame(0, $resolverCalls);
    }

    public function testOriginResolverDoesNotApplyToAssets(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $resolverCalls = 0;
        $url->resolveOriginUsing(function () use (&$resolverCalls): string {
            ++$resolverCalls;

            return 'https://resolved.example.com';
        });

        $this->assertSame('https://request.example.com/app.js', $url->asset('app.js'));
        $this->assertSame(0, $resolverCalls);

        $url->useOrigin('https://explicit.example.com');

        $this->assertSame('https://explicit.example.com/app.js', $url->asset('app.js'));
        $this->assertSame(0, $resolverCalls);
    }

    public function testAssetOriginsTakePrecedenceOverExplicitApplicationOrigin(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/'),
            'https://configured-assets.example.com'
        );

        $url->useOrigin('https://explicit.example.com');

        $this->assertSame('https://configured-assets.example.com/app.js', $url->asset('app.js'));

        $url->useAssetOrigin('https://local-assets.example.com');

        $this->assertSame('https://local-assets.example.com/app.js', $url->asset('app.js'));
    }

    public function testOriginResolverCanBeCleared(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $url->resolveOriginUsing(fn () => 'https://resolved.example.com');
        $this->assertSame('https://resolved.example.com/foo', $url->to('foo'));

        $url->resolveOriginUsing(null);

        $this->assertSame('https://request.example.com/foo', $url->to('foo'));
    }

    public function testOriginResolverReadsEachCoroutineContextIndependently(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $url->resolveOriginUsing(
            fn () => RequestContext::get()?->headers->get('X-Application-Origin')
        );

        [$first, $second] = parallel([
            function () use ($url) {
                RequestContext::set(Request::create(
                    'https://first-request.example.com/',
                    server: ['HTTP_X_APPLICATION_ORIGIN' => 'https://first-origin.example.com']
                ));
                usleep(5000);

                return $url->to('foo');
            },
            function () use ($url) {
                RequestContext::set(Request::create(
                    'https://second-request.example.com/',
                    server: ['HTTP_X_APPLICATION_ORIGIN' => 'https://second-origin.example.com']
                ));
                usleep(2500);

                return $url->to('foo');
            },
        ]);

        $this->assertSame('https://first-origin.example.com/foo', $first);
        $this->assertSame('https://second-origin.example.com/foo', $second);
    }

    public function testForceHttps(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->forceHttps();
        $route = new Route(['GET'], '/foo', ['as' => 'plain']);
        $routes->add($route);

        $this->assertSame('https://www.foo.com/foo', $url->route('plain'));
    }

    public function testForceHttpsCanBeDisabled(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->forceHttps();
        $this->assertSame('https://www.foo.com/foo', $url->to('foo'));

        $url->forceHttps(false);
        $this->assertSame('http://www.foo.com/foo', $url->to('foo'));
    }

    public function testPrevious(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->getRequest()->headers->set('referer', 'http://www.bar.com/');
        $this->assertSame('http://www.bar.com/', $url->previous());

        $url->getRequest()->headers->remove('referer');
        $this->assertEquals($url->to('/'), $url->previous());

        $this->assertEquals($url->to('/foo'), $url->previous('/foo'));
    }

    public function testPreviousPath(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->getRequest()->headers->set('referer', 'http://www.foo.com?baz=bah');
        $this->assertSame('/', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.foo.com/?baz=bah');
        $this->assertSame('/', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.foo.com/bar?baz=bah');
        $this->assertSame('/bar', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.bar.com/foo');
        $this->assertSame('/foo', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.bar.com/foo?bar=baz');
        $this->assertSame('/foo', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.bar.com');
        $this->assertSame('/', $url->previousPath());

        $url->getRequest()->headers->remove('referer');
        $this->assertSame('/', $url->previousPath());

        $this->assertSame('/bar', $url->previousPath('/bar'));
    }

    public function testPreviousPathWithBaseUrl(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/subdir/current')
        );

        $url->useOrigin('http://www.foo.com/subdir');

        $url->getRequest()->headers->set('referer', 'http://www.foo.com/subdir/dashboard?x=1');
        $this->assertSame('/dashboard', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.bar.com/foo');
        $this->assertSame('/foo', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.foo.com/subdir');
        $this->assertSame('/', $url->previousPath());

        $url->getRequest()->headers->set('referer', 'http://www.bar.com/subdirfoo');
        $this->assertSame('/subdirfoo', $url->previousPath());
    }

    public function testRouteNotDefinedException(): void
    {
        $this->expectExceptionObject(new RouteNotFoundException('Route [not_exists_route] not defined.'));

        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->route('not_exists_route');
    }

    public function testRouteParametersContainingPercentSignsAreEncoded(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );

        $routes->add(new Route(['GET'], 'foo/{bar}', ['as' => 'foo', function (): void {
        }]));

        // A raw percent sign would be decoded again when the router matches the URL,
        // so the parameter has to survive a round trip through rawurldecode()...
        $this->assertSame('http://www.foo.com/foo/%2566oo', $url->route('foo', ['bar' => '%66oo']));
        $this->assertSame('http://www.foo.com/foo/100%25', $url->route('foo', ['bar' => '100%']));

        $this->assertSame('%66oo', rawurldecode('%2566oo'));
        $this->assertSame('100%', rawurldecode('100%25'));

        // Values without a percent sign are unaffected...
        $this->assertSame('http://www.foo.com/foo/bar', $url->route('foo', ['bar' => 'bar']));
        $this->assertSame('http://www.foo.com/foo/1', $url->route('foo', ['bar' => 1]));
    }

    public function testEncodedRouteParametersAreNotEncodedAgain(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );

        $routes->add(new Route(['GET'], 'foo/{bar}', ['as' => 'foo', function (): void {
        }]));

        // Values that are already URL encoded may be marked as such so they are used as-is...
        $this->assertSame('http://www.foo.com/foo/foo%20bar', $url->route('foo', ['bar' => new EncodedParameter('foo%20bar')]));
        $this->assertSame('http://www.foo.com/foo/%66oo', $url->route('foo', ['bar' => new EncodedParameter('%66oo')]));

        // While plain strings continue to be encoded...
        $this->assertSame('http://www.foo.com/foo/foo%2520bar', $url->route('foo', ['bar' => 'foo%20bar']));
    }

    public function testSignedUrl(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function () {
            return 'secret';
        });

        $route = new Route(['GET'], 'foo', ['as' => 'foo', function () {
        }]);
        $routes->add($route);

        $request = Request::create($url->signedRoute('foo'));

        $this->assertTrue($url->hasValidSignature($request));

        $request = Request::create($url->signedRoute('foo') . '?tampered=true');

        $this->assertFalse($url->hasValidSignature($request));

        $request = Request::create($url->signedRoute('foo') . '&tampered=true');

        $this->assertTrue($url->hasValidSignature($request, ignoreQuery: ['tampered']));

        $this->assertTrue($url->hasValidSignature($request, ignoreQuery: fn ($parameter) => $parameter === 'tampered'));
    }

    public function testNumericQueryParametersAreUrlEncoded(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now()->startOfSecond());

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(fn (): string => 'secret');

        $routes->add(new Route(['GET'], 'foo', ['as' => 'foo', fn (): string => '']));

        $this->assertSame('http://www.foo.com/foo?a=1&expires%3D', $url->route('foo', ['a' => 1, 'expires=']));
        $this->assertSame('http://www.foo.com/foo?01=once&flag', $url->route('foo', ['01' => 'once', 'flag']));

        $request = Request::create($url->temporarySignedRoute('foo', $now->addSecond(), [0 => 'expires=']));

        $this->assertNotSame('', $request->query('expires'));
        $this->assertTrue($url->hasValidSignature($request));

        CarbonImmutable::setTestNow($now->addSeconds(2));

        $this->assertFalse($url->hasValidSignature($request));
    }

    public function testEncodedNumericQueryParametersAreNotEncodedAgain(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $routes->add(new Route(['GET'], 'foo', ['as' => 'foo', fn (): string => '']));

        $this->assertSame('http://www.foo.com/foo?q=000001', $url->route('foo', new EncodedParameter('q=000001')));
        $this->assertSame('http://www.foo.com/foo?a=1&q=000001', $url->route('foo', ['a' => 1, new EncodedParameter('q=000001')]));
        $this->assertSame('http://www.foo.com/foo?foo%20bar', $url->route('foo', [new EncodedParameter('foo%20bar')]));

        $this->assertSame('http://www.foo.com/foo?q%3D000001', $url->route('foo', ['q=000001']));
    }

    #[TestWith(['foo', ['expires'], true])]
    #[TestWith(['foo', ['expires'], false])]
    #[TestWith(['foo', ['signature'], false])]
    #[TestWith(['foo/{expires}', [], true])]
    #[TestWith(['foo/{signature}', ['abc'], false])]
    public function testSignedUrlRejectsReservedNamesAfterSubstitution(string $path, array $parameters, bool $temporary): void
    {
        $url = new UrlGenerator($routes = new RouteCollection, Request::create('http://www.foo.com/'));
        $url->setKeyResolver(fn (): string => 'secret');
        $routes->add(new Route(['GET'], $path, ['as' => 'foo', fn (): string => '']));

        $this->expectExceptionObject(new InvalidArgumentException('reserved'));

        $url->signedRoute('foo', $parameters, $temporary ? CarbonImmutable::now()->addMinute() : null);
    }

    public function testSignedUrlAllowsReservedTextInPositionalRouteValues(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now()->startOfSecond());

        $url = new UrlGenerator($routes = new RouteCollection, Request::create('http://www.foo.com/'));
        $url->setKeyResolver(fn (): string => 'secret');
        $routes->add(new Route(['GET'], 'foo/{slug}', ['as' => 'foo', fn (): string => '']));

        $request = Request::create($url->temporarySignedRoute('foo', $now->addSecond(), ['expires']));

        $this->assertSame('/foo/expires', $request->getPathInfo());
        $this->assertTrue($url->hasValidSignature($request));

        CarbonImmutable::setTestNow($now->addSeconds(2));

        $this->assertFalse($url->hasValidSignature($request));
    }

    // REMOVED: Vapor raw-query datasets; Swoole supplies QUERY_STRING directly.
    public function testSignatureExpirationIsReadFromTheRawQueryString(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $request = Request::create('http://www.foo.com/foo');
        $request->server->set('QUERY_STRING', sprintf('expires=%d', $now->addMinutes(10)->timestamp));

        $url = new UrlGenerator(new RouteCollection, $request);

        $this->assertNull($request->query('expires'));
        $this->assertTrue($url->signatureHasNotExpired($request));

        CarbonImmutable::setTestNow($now->addMinutes(11));

        $this->assertFalse($url->signatureHasNotExpired($request));
    }

    public function testSignatureExpirationRejectsArraysFromTheRawQueryString(): void
    {
        $request = Request::create('http://www.foo.com/foo');
        $request->server->set('QUERY_STRING', 'expires[]=99999999999');

        $url = new UrlGenerator(new RouteCollection, $request);

        $this->assertNull($request->query('expires'));
        $this->assertFalse($url->signatureHasNotExpired($request));
    }

    public function testSignatureExpirationIsReadPastTheInputVariablesLimit(): void
    {
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());

        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(fn (): string => 'secret');
        $routes->add(new Route(['GET'], 'foo', ['as' => 'foo', fn (): string => '']));

        $signedUrl = $url->temporarySignedRoute('foo', $now->subMinute());
        $signedQuery = parse_url($signedUrl, PHP_URL_QUERY);
        parse_str($signedQuery, $parameters);

        $limit = (int) ini_get('max_input_vars');
        $queryString = str_repeat('signature&', $limit - 1) . 'signature=' . $parameters['signature'] . '&' . $signedQuery;

        // Simulate PHP populating the query parameters, which stops at "max_input_vars"...
        $query = [];
        foreach (array_slice(explode('&', $queryString), 0, $limit) as $parameter) {
            $query = array_replace($query, HeaderUtils::parseQuery($parameter));
        }

        $request = Request::create('http://www.foo.com/foo');
        $request->query->replace($query);
        $request->server->set('QUERY_STRING', $queryString);

        $this->assertNull($request->query('expires'));
        $this->assertTrue($url->hasCorrectSignature($request));
        $this->assertFalse($url->signatureHasNotExpired($request));
        $this->assertFalse($url->hasValidSignature($request));
    }

    public function testSignedUrlDoesNotTrustForwardedPrefixToChangeThePathBeingVerified(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(fn (): string => 'secret');

        $routes->add(new Route(['GET'], 'document/{document}', ['as' => 'document.show', function (): void {
        }]));

        $signedUrl = $url->signedRoute('document.show', ['document' => 1]);

        $request = Request::create(
            'http://www.foo.com/admin/42?' . parse_url($signedUrl, PHP_URL_QUERY),
            'GET',
            [],
            [],
            [],
            [
                'REMOTE_ADDR' => '127.0.0.1',
                'HTTP_X_FORWARDED_PREFIX' => '/document/1?',
            ]
        );
        RequestContext::set($request);
        $request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PREFIX);

        $this->assertFalse($url->hasValidSignature($request));
    }

    public function testSignedUrlWithTrustedProxyMountPrefix(): void
    {
        $url = new UrlGenerator($routes = new RouteCollection, Request::create('https://example.test/'));
        $routes->add(new Route(['GET'], 'document/{document}', ['as' => 'document.show']));
        $url->setKeyResolver(static fn (): string => 'secret');
        $url->useOrigin('https://example.test/application');

        $signed = $url->signedRoute('document.show', ['document' => 1]);
        $request = Request::create('https://example.test/document/1?' . parse_url($signed, PHP_URL_QUERY), server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PREFIX' => '/application',
        ]);
        RequestContext::set($request);
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PREFIX);

        $this->assertTrue($url->hasValidSignature($request));

        $request->query->set('signature', 'invalid');

        $this->assertFalse($url->hasValidSignature($request));
    }

    public function testSignedUrlImplicitModelBinding(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function () {
            return 'secret';
        });

        $route = new Route(['GET'], 'foo/{user:uuid}', ['as' => 'foo', function () {
        }]);
        $routes->add($route);

        $user = new RoutingUrlGeneratorTestUser(['uuid' => '0231d4ac-e9e3-4452-a89a-4427cfb23c3e']);

        $request = Request::create($url->signedRoute('foo', $user));

        $this->assertTrue($url->hasValidSignature($request));
    }

    public function testSignedRelativeUrl(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function (): string {
            return 'secret';
        });

        $route = new Route(['GET'], 'foo', ['as' => 'foo', function (): void {
        }]);
        $routes->add($route);

        $result = $url->signedRoute('foo', [], null, false);

        $request = Request::create($result);

        $this->assertTrue($url->hasValidSignature($request, false));

        $request = Request::create($url->signedRoute('foo', [], null, false) . '?tampered=true');

        $this->assertFalse($url->hasValidSignature($request, false));

        $routes->add(new Route(['GET'], '/', ['as' => 'home']));

        $request = Request::create($url->signedRoute('home', [], null, false));

        $this->assertTrue($url->hasValidRelativeSignature($request));

        $request->query->set('signature', 'invalid');

        $this->assertFalse($url->hasValidRelativeSignature($request));
    }

    public function testSignedUrlParameterCannotBeNamedSignature(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function (): string {
            return 'secret';
        });

        $route = new Route(['GET'], 'foo/{signature}', ['as' => 'foo', function (): void {
        }]);
        $routes->add($route);

        $this->expectExceptionObject(new InvalidArgumentException('reserved'));

        Request::create($url->signedRoute('foo', ['signature' => 'bar']));
    }

    public function testSignedUrlParameterCannotBeNamedExpires(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function (): string {
            return 'secret';
        });

        $route = new Route(['GET'], 'foo/{expires}', ['as' => 'foo', function (): void {
        }]);
        $routes->add($route);

        $this->expectExceptionObject(new InvalidArgumentException('reserved'));

        Request::create($url->signedRoute('foo', ['expires' => 253402300799]));
    }

    public function testRouteGenerationWithBackedEnums(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $namedRoute = new Route(['GET'], '/foo/{bar}', ['as' => 'foo.bar']);
        $routes->add($namedRoute);

        $this->assertSame('http://www.foo.com/foo/fruits', $url->route('foo.bar', CategoryBackedEnum::Fruits));
    }

    public function testRouteGenerationWithNestedBackedEnums(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $namedRoute = new Route(['GET'], '/foo', ['as' => 'foo']);
        $routes->add($namedRoute);

        $this->assertSame(
            'http://www.foo.com/foo?filter%5B0%5D=people&filter%5B1%5D=fruits',
            $url->route('foo', ['filter' => [CategoryBackedEnum::People, CategoryBackedEnum::Fruits]]),
        );
    }

    public function testGeneratingUrlsLeavesReferencedParametersUntouched(): void
    {
        $url = new UrlGenerator($routes = new RouteCollection, Request::create('https://example.test'));
        $routes->add(new Route('GET', 'items', ['as' => 'items']));
        $category = CategoryBackedEnum::Fruits;
        $enabled = true;

        $this->assertSame('/items?filter%5B0%5D=fruits', $url->route('items', ['filter' => [&$category]], false));
        $this->assertSame(CategoryBackedEnum::Fruits, $category);
        $this->assertSame('https://example.test/items/1', $url->to('items', [&$enabled]));
        $this->assertTrue($enabled);
    }

    public function testRouteGenerationWithUnitEnums(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $namedRoute = new Route(['GET'], '/foo/{bar}', ['as' => 'foo.bar']);
        $routes->add($namedRoute);

        $this->assertSame('http://www.foo.com/foo/Fruits', $url->route('foo.bar', CategoryEnum::Fruits));
    }

    public function testRouteGenerationWithNestedUnitEnums(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $namedRoute = new Route(['GET'], '/foo', ['as' => 'foo']);
        $routes->add($namedRoute);

        $this->assertSame(
            'http://www.foo.com/foo?filter%5B0%5D=People&filter%5B1%5D=Fruits',
            $url->route('foo', ['filter' => [CategoryEnum::People, CategoryEnum::Fruits]]),
        );
    }

    public function testRouteParameterDelimitersRemainEncodedAsData(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $routes->add(new Route(['GET'], '/keys/{key}', ['as' => 'keys.show']));
        $routes->add(
            (new Route(['GET'], '/keys/{key}', ['as' => 'tenant.keys.show']))
                ->domain('{tenant}.example.com')
        );
        $routes->add(new Route(['GET'], '/dashboard', ['as' => 'root.dashboard']));

        $this->assertSame(
            'http://www.foo.com/keys/report%3Fv2%23final%252F.pdf?q=1',
            $url->route('keys.show', ['key' => 'report?v2#final%2F.pdf', 'q' => 1]),
        );
        $this->assertSame(
            'http://www.foo.com/keys/report%7Bdraft%7D.pdf',
            $url->route('keys.show', ['key' => 'report{draft}.pdf']),
        );
        $this->assertSame(
            'http://www.foo.com/keys/a%7Bx%7Db?extra',
            $url->route('keys.show', ['key' => 'a{x}b', 'extra']),
        );
        $this->assertSame(
            'http://www.foo.com/keys/positional%3Fvalue',
            $url->route('keys.show', ['positional?value']),
        );
        $this->assertSame(
            'http://www.foo.com/keys/stringable%23value',
            $url->route('keys.show', Str::of('stringable#value')),
        );
        $this->assertSame(
            'http://www.foo.com/keys/pend%3Fing',
            $url->route('keys.show', DelimitedRouteParameter::Pending),
        );
        $this->assertSame(
            'http://tenant%3Fvalue.example.com/keys/key',
            $url->route('tenant.keys.show', ['tenant' => 'tenant?value', 'key' => 'key']),
        );

        $url->useOrigin('http://{tenant}.example.com');
        $url->defaults(['tenant' => '100%']);

        $this->assertSame('http://100%25.example.com/dashboard', $url->route('root.dashboard'));
    }

    public function testSignedUrlWithKeyResolver(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            $request = Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function () {
            return 'first-secret';
        });

        $route = new Route(['GET'], 'foo', ['as' => 'foo', function () {
        }]);
        $routes->add($route);

        $firstRequest = Request::create($url->signedRoute('foo'));

        $this->assertTrue($url->hasValidSignature($firstRequest));

        $request = Request::create($url->signedRoute('foo') . '?tampered=true');

        $this->assertFalse($url->hasValidSignature($request));

        $url2 = $url->withKeyResolver(function () {
            return 'second-secret';
        });

        $this->assertFalse($url2->hasValidSignature($firstRequest));

        $secondRequest = Request::create($url2->signedRoute('foo'));

        $this->assertTrue($url2->hasValidSignature($secondRequest));
        $this->assertFalse($url->hasValidSignature($secondRequest));

        // Key resolver also supports multiple keys, for app key rotation via the config "app.previous_keys"
        $url3 = $url->withKeyResolver(function () {
            return ['first-secret', 'second-secret'];
        });

        $this->assertTrue($url3->hasValidSignature($firstRequest));
        $this->assertTrue($url3->hasValidSignature($secondRequest));
    }

    public function testSignedUrlWithArraySignatureReturnsFalseWithoutWarning(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function () {
            return 'secret';
        });

        $route = new Route(['GET'], 'foo', ['as' => 'foo', function () {
        }]);
        $routes->add($route);

        // ?signature[]=foo&signature[]=bar previously raised an
        // "Array to string conversion" warning.
        $request = Request::create('http://www.foo.com/foo?signature[]=foo&signature[]=bar');

        set_error_handler(static function (int $errorNumber, string $errorMessage) {
            throw new ErrorException($errorMessage, 0, $errorNumber);
        }, E_WARNING);

        try {
            $this->assertFalse($url->hasCorrectSignature($request));
            $this->assertFalse($url->hasValidSignature($request));
        } finally {
            restore_error_handler();
        }
    }

    #[TestWith(['expires[]=99999999999'])]
    #[TestWith(['expires=99999999999&expires'])]
    #[TestWith(['expires=abc'])]
    #[TestWith(['expires=0'])]
    public function testSignedUrlWithInvalidExpiresReturnsFalse(string $query): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );
        $url->setKeyResolver(function () {
            return 'secret';
        });

        $signature = hash_hmac('sha256', 'http://www.foo.com/foo?' . $query, 'secret');
        $request = Request::create('http://www.foo.com/foo?' . $query . '&signature=' . $signature);

        $this->assertFalse($url->signatureHasNotExpired($request));
        $this->assertFalse($url->hasValidSignature($request));
    }

    public function testMissingNamedRouteResolution(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('http://www.foo.com/')
        );

        $url->resolveMissingNamedRoutesUsing(fn ($name, $parameters, $absolute) => 'test-url');

        $this->assertSame('test-url', $url->route('foo'));
    }

    public function testPassedParametersHavePrecedenceOverDefaults(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'tenant' => 'defaultTenant',
        ]);

        $route = new Route(['GET'], 'bar/{tenant}/{post}', ['as' => 'bar', fn () => '']);
        $routes->add($route);

        // Named parameters
        $this->assertSame(
            'https://www.foo.com/bar/concreteTenant/concretePost',
            $url->route('bar', [
                'tenant' => tap(new RoutableInterfaceStub, fn ($x) => $x->key = 'concreteTenant'),
                'post' => tap(new RoutableInterfaceStub, fn ($x) => $x->key = 'concretePost'),
            ]),
        );

        // Positional parameters
        $this->assertSame(
            'https://www.foo.com/bar/concreteTenant/concretePost',
            $url->route('bar', [
                tap(new RoutableInterfaceStub, fn ($x) => $x->key = 'concreteTenant'),
                tap(new RoutableInterfaceStub, fn ($x) => $x->key = 'concretePost'),
            ]),
        );
    }

    public function testBooleanRouteParametersUseRoutingScalarFormat(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $routes->add(new Route(['GET'], 'features/{enabled}/{disabled}', ['as' => 'features', fn () => '']));
        $routes->add(
            (new Route(['GET'], 'features/{enabled}', ['as' => 'domain-features', fn () => '']))
                ->domain('{tenant}.example.com')
        );

        $this->assertSame(
            'https://www.foo.com/features/1/0',
            $url->route('features', ['enabled' => true, 'disabled' => false])
        );
        $this->assertSame(
            'https://1.example.com/features/0',
            $url->route('domain-features', ['tenant' => true, 'enabled' => false])
        );
    }

    public function testBindingFieldDefaultRemainsAuthoritativeForExplicitNull(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'team' => 'plain-team',
            'team:slug' => 'bound-team',
        ]);
        $routes->add(new Route(['GET'], 'teams/{team:slug}', ['as' => 'teams.show', fn () => '']));

        $this->assertSame(
            'https://www.foo.com/teams/bound-team',
            $url->route('teams.show', ['team' => null])
        );
    }

    public function testPlainDefaultDoesNotSatisfyBoundRouteParameter(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['team' => 'plain-team']);
        $routes->add(new Route(['GET'], 'teams/{team:slug}', ['as' => 'teams.show', fn () => '']));

        $this->expectException(UrlGenerationException::class);

        $url->route('teams.show');
    }

    public function testBindingAwareDefaultSuppliesRouteDomainParameter(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['team:slug' => 'bound-team']);
        $routes->add(
            (new Route(['GET'], 'dashboard', ['as' => 'domain-dashboard', fn () => '']))
                ->domain('{team:slug}.example.com')
        );

        $this->assertSame('https://bound-team.example.com/dashboard', $url->route('domain-dashboard'));
    }

    public function testConsumedRootDefaultsDoNotLeakIntoTheQueryString(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->useOrigin('https://{tenant}.example.com');
        $url->defaults(['tenant' => 'default-tenant']);
        $routes->add(new Route(['GET'], 'dashboard', ['as' => 'root-dashboard', fn () => '']));

        $this->assertSame('https://default-tenant.example.com/dashboard', $url->route('root-dashboard'));
        $this->assertSame('https://default-tenant.example.com/dashboard', $url->route('root-dashboard', ['tenant' => null]));
        $this->assertSame('https://default-tenant.example.com/dashboard', $url->route('root-dashboard', ['tenant' => '']));
        $this->assertSame('https://explicit.example.com/dashboard', $url->route('root-dashboard', ['tenant' => 'explicit']));
    }

    public function testForcedRootAndRouteParameterCollisionThrows(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->useOrigin('https://{tenant}.example.com');
        $url->defaults(['tenant' => 'default-tenant']);
        $routes->add(new Route(['GET'], 'dashboard/{tenant}', ['as' => 'tenant-dashboard', fn () => '']));

        $this->expectException(UrlGenerationException::class);

        $url->route('tenant-dashboard', ['tenant' => 'explicit']);
    }

    public function testDefaultResolverPrecedence(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'worker' => 'worker',
            'shared' => 'worker',
        ]);
        $url->resolveDefaultsUsing(fn () => [
            'resolved' => 'resolved',
            'shared' => 'resolved',
        ]);
        $url->useDefaults([
            'local' => 'local',
            'shared' => 'local',
        ]);

        $routes->add(new Route(
            ['GET'],
            '{worker}/{resolved}/{local}/{shared}',
            ['as' => 'defaults', fn () => '']
        ));

        $this->assertSame(
            'https://www.foo.com/worker/resolved/local/explicit',
            $url->route('defaults', ['shared' => 'explicit'])
        );
    }

    public function testNullDefaultResolverPreservesStoredDefaults(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        $url->resolveDefaultsUsing(fn () => null);
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->assertSame('https://www.foo.com/en/dashboard', $url->route('dashboard'));
    }

    public function testDefaultResolverCanBeCleared(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        $url->resolveDefaultsUsing(fn () => ['locale' => 'fr']);
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->assertSame('https://www.foo.com/fr/dashboard', $url->route('dashboard'));

        $url->resolveDefaultsUsing(null);

        $this->assertSame('https://www.foo.com/en/dashboard', $url->route('dashboard'));
    }

    public function testDefaultResolverUsesOneSnapshotForRouteDomainAndPath(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $resolverCalls = 0;
        $url->resolveDefaultsUsing(function () use (&$resolverCalls): array {
            ++$resolverCalls;

            return [
                'account' => "account-{$resolverCalls}",
                'locale' => "locale-{$resolverCalls}",
            ];
        });

        $routes->add(new Route(['GET'], '{locale}/dashboard', [
            'as' => 'dashboard',
            'domain' => '{account}.example.com',
            fn () => '',
        ]));

        $this->assertSame(
            'https://account-1.example.com/locale-1/dashboard',
            $url->route('dashboard')
        );
        $this->assertSame(1, $resolverCalls);
    }

    public function testDefaultResolverIsEvaluatedForEachRouteGeneration(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $locale = 'en';
        $url->resolveDefaultsUsing(function () use (&$locale): array {
            return ['locale' => $locale];
        });
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->assertSame('https://www.foo.com/en/dashboard', $url->route('dashboard'));

        $locale = 'fr';

        $this->assertSame('https://www.foo.com/fr/dashboard', $url->route('dashboard'));
    }

    public function testUseDefaultsReplacesAndClearsCoroutineDefaults(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->useDefaults(['locale' => 'en', 'account' => 'first']);
        $url->useDefaults(['locale' => 'fr']);

        $this->assertSame(['locale' => 'fr'], $url->getDefaultParameters());

        $url->useDefaults(null);

        $this->assertSame([], $url->getDefaultParameters());
    }

    public function testDefaultParameterOverridesCanBeRestored(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://request.example.com/')
        );

        $url->defaults(['locale' => 'en', 'worker' => 'worker']);
        $locale = 'fr';
        $url->resolveDefaultsUsing(function () use (&$locale): array {
            return ['locale' => $locale];
        });

        $previous = $url->getDefaultParameterOverrides();

        $this->assertSame([], $previous);

        $url->useDefaults(['locale' => 'it']);
        $this->assertSame(['locale' => 'it'], $url->getDefaultParameterOverrides());

        $url->useDefaults($previous);
        $locale = 'de';

        $this->assertSame([], $url->getDefaultParameterOverrides());
        $this->assertSame(['locale' => 'de', 'worker' => 'worker'], $url->getDefaultParameters());

        RequestContext::set(Request::create('https://request.example.com/'));
        $url->defaults(['locale' => 'nl']);
        $previous = $url->getDefaultParameterOverrides();

        $this->assertSame(['locale' => 'nl'], $previous);

        $url->useDefaults(['locale' => 'it']);
        $url->useDefaults($previous);

        $this->assertSame(['locale' => 'nl', 'worker' => 'worker'], $url->getDefaultParameters());

        $url->useDefaults(null);

        $this->assertSame([], $url->getDefaultParameterOverrides());
        $this->assertSame(['locale' => 'de', 'worker' => 'worker'], $url->getDefaultParameters());
    }

    public function testUseDefaultsIsIsolatedAcrossNonHttpCoroutines(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        [$first, $second] = parallel([
            function () use ($url) {
                $url->useDefaults(['locale' => 'en']);
                usleep(5000);

                return $url->route('dashboard');
            },
            function () use ($url) {
                $url->useDefaults(['locale' => 'fr']);
                usleep(2500);

                return $url->route('dashboard');
            },
        ]);

        $this->assertSame('https://www.foo.com/en/dashboard', $first);
        $this->assertSame('https://www.foo.com/fr/dashboard', $second);
        $this->assertSame([], $url->getDefaultParameters());
    }

    public function testRequestDefaultsAreIsolatedAcrossCoroutines(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        [$first, $second] = parallel([
            function () use ($url) {
                RequestContext::set(Request::create('https://first.example.com/'));
                $url->defaults(['locale' => 'en']);
                usleep(5000);

                return $url->route('dashboard');
            },
            function () use ($url) {
                RequestContext::set(Request::create('https://second.example.com/'));
                $url->defaults(['locale' => 'fr']);
                usleep(2500);

                return $url->route('dashboard');
            },
        ]);

        $this->assertSame('https://first.example.com/en/dashboard', $first);
        $this->assertSame('https://second.example.com/fr/dashboard', $second);
    }

    public function testAssetOriginsAreIsolatedAcrossCoroutines(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://www.foo.com/'),
            'https://assets.example.com'
        );

        [$first, $second, $default] = parallel([
            function () use ($url) {
                RequestContext::set(Request::create('https://first.example.com/'));
                $url->useAssetOrigin('https://first-assets.example.com');
                usleep(5000);

                return $url->asset('foo/bar');
            },
            function () use ($url) {
                RequestContext::set(Request::create('https://second.example.com/'));
                $url->useAssetOrigin('https://second-assets.example.com');
                usleep(2500);

                return $url->asset('foo/bar');
            },
            function () use ($url) {
                RequestContext::set(Request::create('https://third.example.com/'));

                return $url->asset('foo/bar');
            },
        ]);

        $this->assertSame('https://first-assets.example.com/foo/bar', $first);
        $this->assertSame('https://second-assets.example.com/foo/bar', $second);
        $this->assertSame('https://assets.example.com/foo/bar', $default);
    }

    public function testOriginsAreIsolatedAcrossCoroutines(): void
    {
        $url = new UrlGenerator(
            new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        [$first, $second, $default] = parallel([
            function () use ($url) {
                RequestContext::set(Request::create('https://first.example.com/'));
                $url->useOrigin('https://first-origin.example.com');
                usleep(5000);

                return $url->to('foo/bar');
            },
            function () use ($url) {
                RequestContext::set(Request::create('https://second.example.com/'));
                $url->useOrigin('https://second-origin.example.com');
                usleep(2500);

                return $url->to('foo/bar');
            },
            function () use ($url) {
                RequestContext::set(Request::create('https://third.example.com/'));

                return $url->to('foo/bar');
            },
        ]);

        $this->assertSame('https://first-origin.example.com/foo/bar', $first);
        $this->assertSame('https://second-origin.example.com/foo/bar', $second);
        $this->assertSame('https://third.example.com/foo/bar', $default);
    }

    public function testGlobalDefaultsAreVisibleAcrossRequestCoroutines(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        [$first, $second] = parallel([
            function () use ($url) {
                RequestContext::set(Request::create('https://first.example.com/'));
                usleep(5000);

                return $url->route('dashboard');
            },
            function () use ($url) {
                RequestContext::set(Request::create('https://second.example.com/'));
                usleep(2500);

                return $url->route('dashboard');
            },
        ]);

        $this->assertSame('https://first.example.com/en/dashboard', $first);
        $this->assertSame('https://second.example.com/en/dashboard', $second);
    }

    public function testRequestDefaultsOverrideGlobalDefaults(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en', 'tenant' => 'global']);
        RequestContext::set(Request::create('https://request.example.com/'));
        $url->defaults(['locale' => 'fr']);

        $routes->add(new Route(['GET'], '{locale}/{tenant}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->assertSame('https://request.example.com/fr/global/dashboard', $url->route('dashboard'));
    }

    public function testRequestDefaultsCanMaskGlobalDefaultsWithNull(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults(['locale' => 'en']);
        RequestContext::set(Request::create('https://request.example.com/'));
        $url->defaults(['locale' => null]);

        $routes->add(new Route(['GET'], '{locale}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->expectException(UrlGenerationException::class);

        $url->route('dashboard');
    }

    public function testRequestDefaultsAccumulate(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        RequestContext::set(Request::create('https://request.example.com/'));
        $url->defaults(['locale' => 'en']);
        $url->defaults(['tenant' => 'acme']);

        $routes->add(new Route(['GET'], '{locale}/{tenant}/dashboard', ['as' => 'dashboard', fn () => '']));

        $this->assertSame('https://request.example.com/en/acme/dashboard', $url->route('dashboard'));
    }

    public function testComplexRouteGenerationWithDefaultsAndBindingFields(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'tenant' => 'defaultTenant',
            'tenant:slug' => 'defaultTenantSlug',
            'team' => 'defaultTeam',
            'team:slug' => 'defaultTeamSlug',
            'user' => 'defaultUser',
            'user:slug' => 'defaultUserSlug',
        ]);

        $keyParam = fn ($value) => tap(new RoutableInterfaceStub, fn ($routable) => $routable->key = $value);
        $slugParam = fn ($value) => tap(new RoutableInterfaceStub, fn ($routable) => $routable->slug = $value);

        /**
         * One parameter with a default value, one without a default value.
         *
         * No binding fields.
         */
        $route = new Route(['GET'], 'tenantPost/{tenant}/{post}', ['as' => 'tenantPost', fn () => '']);
        $routes->add($route);

        // tenantPost: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPost/concreteTenant/concretePost',
            $url->route('tenantPost', [$keyParam('concreteTenant'), $keyParam('concretePost')]),
        );

        // tenantPost: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantPost/concreteTenant/concretePost',
            $url->route('tenantPost', ['tenant' => $keyParam('concreteTenant'), 'post' => $keyParam('concretePost')]),
        );

        // tenantPost: Tenant (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPost/defaultTenant/concretePost',
            $url->route('tenantPost', [$keyParam('concretePost')]),
        );

        // tenantPost: Tenant (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPost/defaultTenant/concretePost',
            $url->route('tenantPost', ['post' => $keyParam('concretePost')]),
        );

        /**
         * One parameter with a default value, one without a default value.
         *
         * Binding field for the first {tenant} parameter with a default value.
         */
        $route = new Route(['GET'], 'tenantSlugPost/{tenant:slug}/{post}', ['as' => 'tenantSlugPost', fn () => '']);
        $routes->add($route);

        // tenantSlugPost: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/concreteTenantSlug/concretePost',
            $url->route('tenantSlugPost', [$slugParam('concreteTenantSlug'), $keyParam('concretePost')]),
        );

        // tenantSlugPost: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/concreteTenantSlug/concretePost',
            $url->route('tenantSlugPost', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost')]),
        );

        // tenantSlugPost: Tenant (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/defaultTenantSlug/concretePost',
            $url->route('tenantSlugPost', [$keyParam('concretePost')]),
        );

        // tenantSlugPost: Tenant (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/defaultTenantSlug/concretePost',
            $url->route('tenantSlugPost', ['post' => $keyParam('concretePost')]),
        );

        // Repeat the two assertions above without the 'tenant' default (without slug)
        $url->defaults(['tenant' => null]);

        // tenantSlugPost: Tenant (with default) omitted, post passed positionally, with the default value for 'tenant' (without slug) removed
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/defaultTenantSlug/concretePost',
            $url->route('tenantSlugPost', [$keyParam('concretePost')]),
        );

        // tenantSlugPost: Tenant (with default) omitted, post passed using key, with the default value for 'tenant' (without slug) removed
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/defaultTenantSlug/concretePost',
            $url->route('tenantSlugPost', ['post' => $keyParam('concretePost')]),
        );

        // Revert the default value for the tenant parameter back
        $url->defaults(['tenant' => 'defaultTenant']);

        /**
         * One parameter with a default value, one without a default value.
         *
         * Binding field for the second parameter without a default value.
         *
         * This is the only route in this test where we use a binding field
         * for a parameter that does not have a default value and is not
         * the first parameter. This is the simplest scenario so it doesn't
         * need to be tested as repetitively as the other scenarios which are
         * all special in some way.
         */
        $route = new Route(['GET'], 'tenantPostSlug/{tenant}/{post:slug}', ['as' => 'tenantPostSlug', fn () => '']);
        $routes->add($route);

        // tenantPostSlug: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostSlug/concreteTenant/concretePostSlug',
            $url->route('tenantPostSlug', [$keyParam('concreteTenant'), $slugParam('concretePostSlug')]),
        );

        // tenantPostSlug: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantPostSlug/concreteTenant/concretePostSlug',
            $url->route('tenantPostSlug', ['tenant' => $keyParam('concreteTenant'), 'post' => $slugParam('concretePostSlug')]),
        );

        // tenantPostSlug: Tenant (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostSlug/defaultTenant/concretePostSlug',
            $url->route('tenantPostSlug', [$slugParam('concretePostSlug')]),
        );

        // tenantPostSlug: Tenant (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostSlug/defaultTenant/concretePostSlug',
            $url->route('tenantPostSlug', ['post' => $slugParam('concretePostSlug')]),
        );

        /**
         * Two parameters with a default value, one without.
         *
         * Having established that passing parameters by key works fine above,
         * we mainly test positional parameters in variations of this route.
         */
        $route = new Route(['GET'], 'tenantTeamPost/{tenant}/{team}/{post}', ['as' => 'tenantTeamPost', fn () => '']);
        $routes->add($route);

        // tenantTeamPost: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamPost/concreteTenant/concreteTeam/concretePost',
            $url->route('tenantTeamPost', [$keyParam('concreteTenant'), $keyParam('concreteTeam'), $keyParam('concretePost')]),
        );

        // tenantTeamPost: Tenant (with default) omitted, team and post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamPost/defaultTenant/concreteTeam/concretePost',
            $url->route('tenantTeamPost', [$keyParam('concreteTeam'), $keyParam('concretePost')]),
        );

        // tenantTeamPost: Tenant and team (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamPost/defaultTenant/defaultTeam/concretePost',
            $url->route('tenantTeamPost', [$keyParam('concretePost')]),
        );

        // tenantTeamPost: Tenant passed by key, team (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamPost/concreteTenant/defaultTeam/concretePost',
            $url->route('tenantTeamPost', ['tenant' => $keyParam('concreteTenant'), $keyParam('concretePost')]),
        );

        /**
         * Two parameters with a default value, one without.
         *
         * The first {tenant} parameter also has a binding field.
         */
        $route = new Route(['GET'], 'tenantSlugTeamPost/{tenant:slug}/{team}/{post}', ['as' => 'tenantSlugTeamPost', fn () => '']);
        $routes->add($route);

        // tenantSlugTeamPost: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamPost/concreteTenantSlug/concreteTeam/concretePost',
            $url->route('tenantSlugTeamPost', [$slugParam('concreteTenantSlug'), $keyParam('concreteTeam'), $keyParam('concretePost')]),
        );

        // tenantSlugTeamPost: Tenant (with default) omitted, team and post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamPost/defaultTenantSlug/concreteTeam/concretePost',
            $url->route('tenantSlugTeamPost', [$keyParam('concreteTeam'), $keyParam('concretePost')]),
        );

        // tenantSlugTeamPost: Tenant and team (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamPost/defaultTenantSlug/defaultTeam/concretePost',
            $url->route('tenantSlugTeamPost', [$keyParam('concretePost')]),
        );

        // tenantSlugTeamPost: Tenant passed by key, team (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamPost/concreteTenantSlug/defaultTeam/concretePost',
            $url->route('tenantSlugTeamPost', ['tenant' => $slugParam('concreteTenantSlug'), $keyParam('concretePost')]),
        );

        /**
         * Two parameters with a default value, one without.
         *
         * The second {team} parameter also has a binding field.
         */
        $route = new Route(['GET'], 'tenantTeamSlugPost/{tenant}/{team:slug}/{post}', ['as' => 'tenantTeamSlugPost', fn () => '']);
        $routes->add($route);

        // tenantTeamSlugPost: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamSlugPost/concreteTenant/concreteTeamSlug/concretePost',
            $url->route('tenantTeamSlugPost', [$keyParam('concreteTenant'), $slugParam('concreteTeamSlug'), $keyParam('concretePost')]),
        );

        // tenantTeamSlugPost: Tenant (with default) omitted, team and post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamSlugPost/defaultTenant/concreteTeamSlug/concretePost',
            $url->route('tenantTeamSlugPost', [$slugParam('concreteTeamSlug'), $keyParam('concretePost')]),
        );

        // tenantTeamSlugPost: Tenant and team (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamSlugPost/defaultTenant/defaultTeamSlug/concretePost',
            $url->route('tenantTeamSlugPost', [$keyParam('concretePost')]),
        );

        // tenantTeamSlugPost: Tenant passed by key, team (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantTeamSlugPost/concreteTenantSlug/defaultTeamSlug/concretePost',
            $url->route('tenantTeamSlugPost', ['tenant' => $keyParam('concreteTenantSlug'), $keyParam('concretePost')]),
        );

        /**
         * Two parameters with a default value, one without.
         *
         * Both parameters with default values, {tenant} and {team}, also have binding fields.
         */
        $route = new Route(['GET'], 'tenantSlugTeamSlugPost/{tenant:slug}/{team:slug}/{post}', ['as' => 'tenantSlugTeamSlugPost', fn () => '']);
        $routes->add($route);

        // tenantSlugTeamSlugPost: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamSlugPost/concreteTenantSlug/concreteTeamSlug/concretePost',
            $url->route('tenantSlugTeamSlugPost', [$slugParam('concreteTenantSlug'), $slugParam('concreteTeamSlug'), $keyParam('concretePost')]),
        );

        // tenantSlugTeamSlugPost: Tenant (with default) omitted, team and post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamSlugPost/defaultTenantSlug/concreteTeamSlug/concretePost',
            $url->route('tenantSlugTeamSlugPost', [$slugParam('concreteTeamSlug'), $keyParam('concretePost')]),
        );

        // tenantSlugTeamSlugPost: Tenant and team (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamSlugPost/defaultTenantSlug/defaultTeamSlug/concretePost',
            $url->route('tenantSlugTeamSlugPost', [$keyParam('concretePost')]),
        );

        // tenantSlugTeamSlugPost: Tenant passed by key, team (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugTeamSlugPost/concreteTenantSlug/defaultTeamSlug/concretePost',
            $url->route('tenantSlugTeamSlugPost', ['tenant' => $slugParam('concreteTenantSlug'), $keyParam('concretePost')]),
        );

        /**
         * One parameter without a default value, one with a default value.
         *
         * Importantly, the parameter with the default value comes second.
         */
        $route = new Route(['GET'], 'postUser/{post}/{user}', ['as' => 'postUser', fn () => '']);
        $routes->add($route);

        // postUser: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/postUser/concretePost/concreteUser',
            $url->route('postUser', [$keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // postUser: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/postUser/concretePost/concreteUser',
            // Reversed order just to check it doesn't matter with named parameters
            $url->route('postUser', ['user' => $keyParam('concreteUser'), 'post' => $keyParam('concretePost')]),
        );

        // postUser: User (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/postUser/concretePost/defaultUser',
            $url->route('postUser', [$keyParam('concretePost')]),
        );

        // postUser: User (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/postUser/concretePost/defaultUser',
            $url->route('postUser', ['post' => $keyParam('concretePost')]),
        );

        /**
         * One parameter without a default value, one with a default value.
         *
         * Importantly, the parameter with the default value comes second.
         *
         * In this variation the first parameter, without a default value,
         * also has a binding field.
         */
        $route = new Route(['GET'], 'postSlugUser/{post:slug}/{user}', ['as' => 'postSlugUser', fn () => '']);
        $routes->add($route);

        // postSlugUser: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/postSlugUser/concretePostSlug/concreteUser',
            $url->route('postSlugUser', [$slugParam('concretePostSlug'), $keyParam('concreteUser')]),
        );

        // postSlugUser: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/postSlugUser/concretePostSlug/concreteUser',
            $url->route('postSlugUser', ['post' => $slugParam('concretePostSlug'), 'user' => $keyParam('concreteUser')]),
        );

        // postSlugUser: User (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/postSlugUser/concretePostSlug/defaultUser',
            $url->route('postSlugUser', [$slugParam('concretePostSlug')]),
        );

        // postSlugUser: User (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/postSlugUser/concretePostSlug/defaultUser',
            $url->route('postSlugUser', ['post' => $slugParam('concretePostSlug')]),
        );

        /**
         * One parameter without a default value, one with a default value.
         *
         * Importantly, the parameter with the default value comes second.
         *
         * In this variation the second parameter, with a default value,
         * also has a binding field.
         */
        $route = new Route(['GET'], 'postUserSlug/{post}/{user:slug}', ['as' => 'postUserSlug', fn () => '']);
        $routes->add($route);

        // postUserSlug: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/postUserSlug/concretePost/concreteUserSlug',
            $url->route('postUserSlug', [$keyParam('concretePost'), $slugParam('concreteUserSlug')]),
        );

        // postUserSlug: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/postUserSlug/concretePost/concreteUserSlug',
            $url->route('postUserSlug', ['post' => $keyParam('concretePost'), 'user' => $slugParam('concreteUserSlug')]),
        );

        // postUserSlug: User (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/postUserSlug/concretePost/defaultUserSlug',
            $url->route('postUserSlug', [$keyParam('concretePost')]),
        );

        // postUserSlug: User (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/postUserSlug/concretePost/defaultUserSlug',
            $url->route('postUserSlug', ['post' => $keyParam('concretePost')]),
        );

        /**
         * One parameter without a default value, one with a default value.
         *
         * Importantly, the parameter with the default value comes second.
         *
         * In this variation, both parameters have binding fields.
         */
        $route = new Route(['GET'], 'postSlugUserSlug/{post:slug}/{user:slug}', ['as' => 'postSlugUserSlug', fn () => '']);
        $routes->add($route);

        // postSlugUserSlug: Both parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/postSlugUserSlug/concretePostSlug/concreteUserSlug',
            $url->route('postSlugUserSlug', [$slugParam('concretePostSlug'), $slugParam('concreteUserSlug')]),
        );

        // postSlugUserSlug: Both parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/postSlugUserSlug/concretePostSlug/concreteUserSlug',
            $url->route('postSlugUserSlug', ['post' => $slugParam('concretePostSlug'), 'user' => $slugParam('concreteUserSlug')]),
        );

        // postSlugUserSlug: User (with default) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/postSlugUserSlug/concretePostSlug/defaultUserSlug',
            $url->route('postSlugUserSlug', [$slugParam('concretePostSlug')]),
        );

        // postSlugUserSlug: User (with default) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/postSlugUserSlug/concretePostSlug/defaultUserSlug',
            $url->route('postSlugUserSlug', ['post' => $slugParam('concretePostSlug')]),
        );

        /**
         * Parameter without a default value in between two parameters with default values.
         */
        $route = new Route(['GET'], 'tenantPostUser/{tenant}/{post}/{user}', ['as' => 'tenantPostUser', fn () => '']);
        $routes->add($route);

        // tenantPostUser: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/concreteTenant/concretePost/concreteUser',
            $url->route('tenantPostUser', [$keyParam('concreteTenant'), $keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // tenantPostUser: Tenant parameter omitted, post and user passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/concreteUser',
            $url->route('tenantPostUser', [$keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // tenantPostUser: Both tenant and user (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/defaultUser',
            $url->route('tenantPostUser', [$keyParam('concretePost')]),
        );

        // tenantPostUser: All parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/concreteTenant/concretePost/concreteUser',
            $url->route('tenantPostUser', ['tenant' => $keyParam('concreteTenant'), 'post' => $keyParam('concretePost'), 'user' => $keyParam('concreteUser')]),
        );

        // tenantPostUser: Both tenant and user (with defaults) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/defaultUser',
            $url->route('tenantPostUser', ['post' => $keyParam('concretePost')]),
        );

        // tenantPostUser: Tenant parameter (with default) omitted, post and user passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/concreteUser',
            $url->route('tenantPostUser', ['post' => $keyParam('concretePost'), 'user' => $keyParam('concreteUser')]),
        );

        // tenantPostUser: User parameter (with default) omitted, tenant and post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/concreteTenant/concretePost/defaultUser',
            $url->route('tenantPostUser', ['tenant' => $keyParam('concreteTenant'), 'post' => $keyParam('concretePost')]),
        );

        /**
         * Parameter without a default value in between two parameters with a default value.
         *
         * In this variation of this route, the first {tenant} parameter, with a default value,
         * also has a binding field.
         */
        $route = new Route(['GET'], 'tenantSlugPostUser/{tenant:slug}/{post}/{user}', ['as' => 'tenantSlugPostUser', fn () => '']);
        $routes->add($route);

        // tenantSlugPostUser: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/concreteTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', [$slugParam('concreteTenantSlug'), $keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: Tenant parameter omitted, post and user passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', [$keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: Both tenant and user (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/defaultUser',
            $url->route('tenantSlugPostUser', [$keyParam('concretePost')]),
        );

        // tenantSlugPostUser: All parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/concreteTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost'), 'user' => $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: Both tenant and user (with defaults) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/defaultUser',
            $url->route('tenantSlugPostUser', ['post' => $keyParam('concretePost')]),
        );

        // tenantSlugPostUser: Tenant parameter (with default) omitted, post and user passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', ['post' => $keyParam('concretePost'), 'user' => $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: User parameter (with default) omitted, tenant and post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/concreteTenantSlug/concretePost/defaultUser',
            $url->route('tenantSlugPostUser', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost')]),
        );

        /**
         * Parameter without a default value in between two parameters with a default value.
         *
         * In this variation of this route, the last {user} parameter, with a default value,
         * also has a binding field.
         */
        $route = new Route(['GET'], 'tenantPostUserSlug/{tenant}/{post}/{user:slug}', ['as' => 'tenantPostUserSlug', fn () => '']);
        $routes->add($route);

        // tenantPostUserSlug: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/concreteTenant/concretePost/concreteUserSlug',
            $url->route('tenantPostUserSlug', [$keyParam('concreteTenant'), $keyParam('concretePost'), $slugParam('concreteUserSlug')]),
        );

        // tenantPostUserSlug: Tenant parameter omitted, post and user passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/defaultTenant/concretePost/concreteUserSlug',
            $url->route('tenantPostUserSlug', [$keyParam('concretePost'), $slugParam('concreteUserSlug')]),
        );

        // tenantPostUserSlug: Both tenant and user (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/defaultTenant/concretePost/defaultUserSlug',
            $url->route('tenantPostUserSlug', [$keyParam('concretePost')]),
        );

        // tenantPostUserSlug: All parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/concreteTenant/concretePost/concreteUserSlug',
            $url->route('tenantPostUserSlug', ['tenant' => $keyParam('concreteTenant'), 'post' => $keyParam('concretePost'), 'user' => $slugParam('concreteUserSlug')]),
        );

        // tenantPostUserSlug: Both tenant and user (with defaults) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/defaultTenant/concretePost/defaultUserSlug',
            $url->route('tenantPostUserSlug', ['post' => $keyParam('concretePost')]),
        );

        // tenantPostUserSlug: Tenant parameter (with default) omitted, post and user passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/defaultTenant/concretePost/concreteUserSlug',
            $url->route('tenantPostUserSlug', ['post' => $keyParam('concretePost'), 'user' => $slugParam('concreteUserSlug')]),
        );

        // tenantPostUserSlug: User parameter (with default) omitted, tenant and post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantPostUserSlug/concreteTenant/concretePost/defaultUserSlug',
            $url->route('tenantPostUserSlug', ['tenant' => $keyParam('concreteTenant'), 'post' => $keyParam('concretePost')]),
        );

        /**
         * Parameter without a default value in between two parameters with a default value.
         *
         * In this variation of this route, the first {tenant} parameter, with a default value,
         * also has a binding field.
         */
        $route = new Route(['GET'], 'tenantSlugPostUser/{tenant:slug}/{post}/{user}', ['as' => 'tenantSlugPostUser', fn () => '']);
        $routes->add($route);

        // tenantSlugPostUser: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/concreteTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', [$slugParam('concreteTenantSlug'), $keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: Tenant parameter omitted, post and user passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', [$keyParam('concretePost'), $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: Both tenant and user (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/defaultUser',
            $url->route('tenantSlugPostUser', [$keyParam('concretePost')]),
        );

        // tenantSlugPostUser: All parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/concreteTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost'), 'user' => $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: Both tenant and user (with defaults) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/defaultUser',
            $url->route('tenantSlugPostUser', ['post' => $keyParam('concretePost')]),
        );

        // tenantSlugPostUser: Tenant parameter (with default) omitted, post and user passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/defaultTenantSlug/concretePost/concreteUser',
            $url->route('tenantSlugPostUser', ['post' => $keyParam('concretePost'), 'user' => $keyParam('concreteUser')]),
        );

        // tenantSlugPostUser: User parameter (with default) omitted, tenant and post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUser/concreteTenantSlug/concretePost/defaultUser',
            $url->route('tenantSlugPostUser', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost')]),
        );

        /**
         * Parameter without a default value in between two parameters with a default value.
         *
         * In this variation of this route, both fields with a default value, {tenant} and
         * {user}, also have binding fields.
         */
        $route = new Route(['GET'], 'tenantSlugPostUserSlug/{tenant:slug}/{post}/{user:slug}', ['as' => 'tenantSlugPostUserSlug', fn () => '']);
        $routes->add($route);

        // tenantSlugPostUserSlug: All parameters passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/concreteTenantSlug/concretePost/concreteUserSlug',
            $url->route('tenantSlugPostUserSlug', [$slugParam('concreteTenantSlug'), $keyParam('concretePost'), $slugParam('concreteUserSlug')]),
        );

        // tenantSlugPostUserSlug: Tenant parameter omitted, post and user passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/defaultTenantSlug/concretePost/concreteUserSlug',
            $url->route('tenantSlugPostUserSlug', [$keyParam('concretePost'), $slugParam('concreteUserSlug')]),
        );

        // tenantSlugPostUserSlug: Both tenant and user (with defaults) omitted, post passed positionally
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/defaultTenantSlug/concretePost/defaultUserSlug',
            $url->route('tenantSlugPostUserSlug', [$keyParam('concretePost')]),
        );

        // tenantSlugPostUserSlug: All parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/concreteTenantSlug/concretePost/concreteUserSlug',
            $url->route('tenantSlugPostUserSlug', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost'), 'user' => $slugParam('concreteUserSlug')]),
        );

        // tenantSlugPostUserSlug: Both tenant and user (with defaults) omitted, post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/defaultTenantSlug/concretePost/defaultUserSlug',
            $url->route('tenantSlugPostUserSlug', ['post' => $keyParam('concretePost')]),
        );

        // tenantSlugPostUserSlug: Tenant parameter (with default) omitted, post and user passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/defaultTenantSlug/concretePost/concreteUserSlug',
            $url->route('tenantSlugPostUserSlug', ['post' => $keyParam('concretePost'), 'user' => $slugParam('concreteUserSlug')]),
        );

        // tenantSlugPostUserSlug: User parameter (with default) omitted, tenant and post passed using key
        $this->assertSame(
            'https://www.foo.com/tenantSlugPostUserSlug/concreteTenantSlug/concretePost/defaultUserSlug',
            $url->route('tenantSlugPostUserSlug', ['tenant' => $slugParam('concreteTenantSlug'), 'post' => $keyParam('concretePost')]),
        );
    }

    public function testComplexRouteGenerationWithDefaultsAndMixedParameterSyntax(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'tenant' => 'defaultTenant',
            'user' => 'defaultUser',
        ]);

        /**
         * Parameter without a default value in between two parameters with default values.
         */
        $route = new Route(['GET'], 'tenantPostUser/{tenant}/{post}/{user}', ['as' => 'tenantPostUser', fn () => '']);
        $routes->add($route);

        // If the required post parameter is specified using a key,
        // the positional parameter is used for the user parameter.
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/concreteUser',
            $url->route('tenantPostUser', ['post' => 'concretePost', 'concreteUser']),
        );

        /**
         * Two parameters without default values in between two parameters with default values.
         */
        $route = new Route(['GET'], 'tenantPostCommentUser/{tenant}/{post}/{comment}/{user}', ['as' => 'tenantPostCommentUser', fn () => '']);
        $routes->add($route);

        // Pass first required parameter using a key, second positionally
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/defaultUser',
            $url->route('tenantPostCommentUser', ['post' => 'concretePost', 'concreteComment']),
        );

        // Pass first required parameter positionally, second using a key
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/defaultUser',
            $url->route('tenantPostCommentUser', ['concretePost', 'comment' => 'concreteComment']),
        );

        // Verify that this is order-independent
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/defaultUser',
            $url->route('tenantPostCommentUser', ['comment' => 'concreteComment', 'concretePost']),
        );

        // Both required params passed with keys, positional parameter goes to the user param
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/concreteUser',
            $url->route('tenantPostCommentUser', ['post' => 'concretePost', 'comment' => 'concreteComment', 'concreteUser']),
        );

        // First required param passed with a key, remaining params go to the last two route params
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/concreteUser',
            $url->route('tenantPostCommentUser', ['post' => 'concretePost', 'concreteComment', 'concreteUser']),
        );

        // Comment parameter passed with a key, remaining params filled (last to last)
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/concreteUser',
            $url->route('tenantPostCommentUser', ['concretePost', 'comment' => 'concreteComment', 'concreteUser']),
        );

        // Verify that this is order-independent
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/defaultTenant/concretePost/concreteComment/concreteUser',
            $url->route('tenantPostCommentUser', ['comment' => 'concreteComment', 'concretePost', 'concreteUser']),
        );

        // Both default parameters passed positionally, required parameters passed with keys
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/concreteTenant/concretePost/concreteComment/concreteUser',
            $url->route('tenantPostCommentUser', ['concreteTenant', 'post' => 'concretePost', 'comment' => 'concreteComment', 'concreteUser']),
        );

        // Verify that the positional parameters may come anywhere in the array
        $this->assertSame(
            'https://www.foo.com/tenantPostCommentUser/concreteTenant/concretePost/concreteComment/concreteUser',
            $url->route('tenantPostCommentUser', ['post' => 'concretePost', 'comment' => 'concreteComment', 'concreteTenant', 'concreteUser']),
        );
    }

    public function testDefaultsCanBeCombinedWithExtraQueryParameters(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'tenant' => 'defaultTenant',
            'tenant:slug' => 'defaultTenantSlug',
            'user' => 'defaultUser',
        ]);

        $slugParam = fn ($value) => tap(new RoutableInterfaceStub, fn ($routable) => $routable->slug = $value);

        /**
         * One parameter with a default value, one parameter without a default value.
         */
        $route = new Route(['GET'], 'tenantPost/{tenant}/{post}', ['as' => 'tenantPost', fn () => '']);
        $routes->add($route);

        // tenantPost: Extra positional parameters without values are interpreted as query strings
        $this->assertSame(
            'https://www.foo.com/tenantPost/concreteTenant/concretePost?extraQuery',
            $url->route('tenantPost', ['concreteTenant', 'concretePost', 'extraQuery']),
        );

        // tenantPost: Query parameters without values go at the end
        $this->assertSame(
            'https://www.foo.com/tenantPost/concreteTenant/concretePost?extra=query&extraQuery',
            $url->route('tenantPost', ['concreteTenant', 'concretePost', 'extraQuery', 'extra' => 'query']),
        );

        // tenantPost: Defaults can be used with *named* query parameters
        $this->assertSame(
            'https://www.foo.com/tenantPost/defaultTenant/concretePost?extra=query',
            $url->route('tenantPost', ['concretePost', 'extra' => 'query']),
        );

        // tenantPost: Named query parameters can be placed anywhere in the parameters array
        $this->assertSame(
            'https://www.foo.com/tenantPost/concreteTenant/concretePost?extra=query',
            $url->route('tenantPost', ['concreteTenant', 'extra' => 'query', 'concretePost']),
        );

        /**
         * One parameter with a default value, one parameter without a default value.
         *
         * The first parameter with a default value, {tenant}, also has a binding field.
         */
        $route = new Route(['GET'], 'tenantSlugPost/{tenant:slug}/{post}', ['as' => 'tenantSlugPost', fn () => '']);
        $routes->add($route);

        // tenantSlugPost: Extra positional parameters without values are interpreted as query strings
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/concreteTenantSlug/concretePost?extraQuery',
            $url->route('tenantSlugPost', [$slugParam('concreteTenantSlug'), 'concretePost', 'extraQuery']),
        );

        // tenantSlugPost: Query parameters without values go at the end
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/concreteTenantSlug/concretePost?extra=query&extraQuery',
            $url->route('tenantSlugPost', [$slugParam('concreteTenantSlug'), 'concretePost', 'extraQuery', 'extra' => 'query']),
        );

        // tenantSlugPost: Defaults can be used with *named* query parameters
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/defaultTenantSlug/concretePost?extra=query',
            $url->route('tenantSlugPost', ['concretePost', 'extra' => 'query']),
        );

        // tenantSlugPost: Named query parameters can be placed anywhere in the parameters array
        $this->assertSame(
            'https://www.foo.com/tenantSlugPost/concreteTenantSlug/concretePost?extra=query',
            $url->route('tenantSlugPost', [$slugParam('concreteTenantSlug'), 'extra' => 'query', 'concretePost']),
        );

        /**
         * Parameter without a default value in between two parameters with default values.
         */
        $route = new Route(['GET'], 'tenantPostUser/{tenant}/{post}/{user}', ['as' => 'tenantPostUser', fn () => '']);
        $routes->add($route);

        // tenantPostUser: Query string parameters may be passed positionally if
        // all route parameters are passed as well, i.e. defaults are not used.
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/concreteTenant/concretePost/concreteUser?extraQuery',
            $url->route('tenantPostUser', ['concreteTenant', 'concretePost', 'concreteUser', 'extraQuery']),
        );

        // tenantPostUser: Query string parameters can be passed as key-value
        // pairs if all route params are passed as well, i.e. no defaults.
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/concreteTenant/concretePost/concreteUser?extraQuery',
            $url->route('tenantPostUser', ['concreteTenant', 'concretePost', 'concreteUser', 'extraQuery']),
        );

        // tenantPostUser: With omitted default parameters, query string parameters
        // can only be specified using key-value pairs. Positional query string
        // parameters would be interpreted as route parameters instead.
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/concreteUser?extra=query',
            $url->route('tenantPostUser', ['concretePost', 'concreteUser', 'extra' => 'query']),
        );

        // tenantPostUser: Use defaults for tenant and user, pass post positionally
        // and add an extra query string parameter as a key-value pair.
        $this->assertSame(
            'https://www.foo.com/tenantPostUser/defaultTenant/concretePost/defaultUser?extra=query',
            $url->route('tenantPostUser', ['concretePost', 'extra' => 'query']),
        );
    }

    public function testPositionalValuesAreReservedForRequiredParametersAfterDefaults(): void
    {
        $url = new UrlGenerator($routes = new RouteCollection, Request::create('https://example.test'));
        $url->defaults(['locale' => 'en', 'section' => 'news']);
        $routes->add(new Route('GET', 'posts/{post}/{locale}/{comment}/{tab?}', ['as' => 'comments']));
        $routes->add(new Route('GET', 'posts/{post}/{locale}/{section}', ['as' => 'posts']));

        $this->assertSame('/posts/10/en/20', $url->route('comments', [10, 20], false));
        $this->assertSame('/posts/10/fr/news', $url->route('posts', [10, 'fr'], false));
    }

    public function testExplicitEmptyParameterDoesNotTakeTheNextParametersValue(): void
    {
        $url = new UrlGenerator($routes = new RouteCollection, Request::create('https://example.test'));
        $routes->add(new Route('GET', 'posts/{post}/{tab?}', ['as' => 'posts']));

        $this->expectException(UrlGenerationException::class);
        $this->expectExceptionMessage('Missing parameter: post');

        $url->route('posts', ['post' => '', 'details']);
    }

    public function testUrlGenerationWithOptionalParameters(): void
    {
        $url = new UrlGenerator(
            $routes = new RouteCollection,
            Request::create('https://www.foo.com/')
        );

        $url->defaults([
            'tenant' => 'defaultTenant',
            'user' => 'defaultUser',
        ]);

        /**
         * Route with one required parameter and one optional parameter.
         */
        $route = new Route(['GET'], 'postOptionalMethod/{post}/{method?}', ['as' => 'postOptionalMethod', fn () => '']);
        $routes->add($route);

        $this->assertSame(
            'https://www.foo.com/postOptionalMethod/1',
            $url->route('postOptionalMethod', 1),
        );

        $this->assertSame(
            'https://www.foo.com/postOptionalMethod/1/2',
            $url->route('postOptionalMethod', [1, 2]),
        );

        /**
         * Route with two optional parameters.
         */
        $route = new Route(['GET'], 'optionalPostOptionalMethod/{post}/{method?}', ['as' => 'optionalPostOptionalMethod', fn () => '']);
        $routes->add($route);

        $this->assertSame(
            'https://www.foo.com/optionalPostOptionalMethod/1',
            $url->route('optionalPostOptionalMethod', 1),
        );

        $this->assertSame(
            'https://www.foo.com/optionalPostOptionalMethod/1/2',
            $url->route('optionalPostOptionalMethod', [1, 2]),
        );

        /**
         * Route with one default parameter, one required parameter, and one optional parameter.
         */
        $route = new Route(['GET'], 'tenantPostOptionalMethod/{tenant}/{post}/{method?}', ['as' => 'tenantPostOptionalMethod', fn () => '']);
        $routes->add($route);

        // Passing one parameter
        $this->assertSame(
            'https://www.foo.com/tenantPostOptionalMethod/defaultTenant/concretePost',
            $url->route('tenantPostOptionalMethod', ['concretePost']),
        );

        // Passing two parameters: optional parameter is prioritized over parameter with a default value
        $this->assertSame(
            'https://www.foo.com/tenantPostOptionalMethod/defaultTenant/concretePost/concreteMethod',
            $url->route('tenantPostOptionalMethod', ['concretePost', 'concreteMethod']),
        );

        // Passing all three parameters
        $this->assertSame(
            'https://www.foo.com/tenantPostOptionalMethod/concreteTenant/concretePost/concreteMethod',
            $url->route('tenantPostOptionalMethod', ['concreteTenant', 'concretePost', 'concreteMethod']),
        );

        /**
         * Route with two default parameters, one required parameter, and one optional parameter.
         */
        $route = new Route(['GET'], 'tenantUserPostOptionalMethod/{tenant}/{user}/{post}/{method?}', ['as' => 'tenantUserPostOptionalMethod', fn () => '']);
        $routes->add($route);

        // Passing one parameter
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/defaultTenant/defaultUser/concretePost',
            $url->route('tenantUserPostOptionalMethod', ['concretePost']),
        );

        // Passing two parameters: optional parameter is prioritized over parameters with default values
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/defaultTenant/defaultUser/concretePost/concreteMethod',
            $url->route('tenantUserPostOptionalMethod', ['concretePost', 'concreteMethod']),
        );

        // Passing three parameters: only the leftmost parameter with a default value uses its default value
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/defaultTenant/concreteUser/concretePost/concreteMethod',
            $url->route('tenantUserPostOptionalMethod', ['concreteUser', 'concretePost', 'concreteMethod']),
        );

        // Same as the assertion above, but using some named parameters
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/defaultTenant/concreteUser/concretePost/concreteMethod',
            $url->route('tenantUserPostOptionalMethod', ['user' => 'concreteUser', 'concretePost', 'concreteMethod']),
        );

        // Also using a named parameter, but this time for the post parameter
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/defaultTenant/concreteUser/concretePost/concreteMethod',
            $url->route('tenantUserPostOptionalMethod', ['concreteUser', 'post' => 'concretePost', 'concreteMethod']),
        );

        // Also using a named parameter, but this time for the optional method parameter
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/defaultTenant/concreteUser/concretePost/concreteMethod',
            $url->route('tenantUserPostOptionalMethod', ['concreteUser', 'concretePost', 'method' => 'concreteMethod']),
        );

        // Passing all four parameters
        $this->assertSame(
            'https://www.foo.com/tenantUserPostOptionalMethod/concreteTenant/concreteUser/concretePost/concreteMethod',
            $url->route('tenantUserPostOptionalMethod', ['concreteTenant', 'concreteUser', 'concretePost', 'concreteMethod']),
        );

        /**
         * Route with a default parameter, a required parameter, another default parameter, and finally an optional parameter.
         *
         * This tests interleaved default parameters when combined with optional parameters.
         */
        $route = new Route(['GET'], 'tenantPostUserOptionalMethod/{tenant}/{post}/{user}/{method?}', ['as' => 'tenantPostUserOptionalMethod', fn () => '']);
        $routes->add($route);

        // Passing one parameter
        $this->assertSame(
            'https://www.foo.com/tenantPostUserOptionalMethod/defaultTenant/concretePost/defaultUser',
            $url->route('tenantPostUserOptionalMethod', ['concretePost']),
        );

        // Passing two parameters: optional parameter is prioritized over parameters with default values
        $this->assertSame(
            'https://www.foo.com/tenantPostUserOptionalMethod/defaultTenant/concretePost/defaultUser/concreteMethod',
            $url->route('tenantPostUserOptionalMethod', ['concretePost', 'concreteMethod']),
        );

        // Same as the assertion above, but using some named parameters
        $this->assertSame(
            'https://www.foo.com/tenantPostUserOptionalMethod/defaultTenant/concretePost/defaultUser/concreteMethod',
            $url->route('tenantPostUserOptionalMethod', ['post' => 'concretePost', 'concreteMethod']),
        );

        // Also using a named parameter, but this time for the optional parameter
        $this->assertSame(
            'https://www.foo.com/tenantPostUserOptionalMethod/defaultTenant/concretePost/defaultUser/concreteMethod',
            $url->route('tenantPostUserOptionalMethod', ['concretePost', 'method' => 'concreteMethod']),
        );

        // Passing three parameters: only the leftmost parameter with a default value uses its default value
        $this->assertSame(
            'https://www.foo.com/tenantPostUserOptionalMethod/defaultTenant/concretePost/concreteUser/concreteMethod',
            $url->route('tenantPostUserOptionalMethod', ['concretePost', 'concreteUser', 'concreteMethod']),
        );

        // Passing all four parameters
        $this->assertSame(
            'https://www.foo.com/tenantPostUserOptionalMethod/concreteTenant/concretePost/concreteUser/concreteMethod',
            $url->route('tenantPostUserOptionalMethod', ['concreteTenant', 'concretePost', 'concreteUser', 'concreteMethod']),
        );
    }
}

class RoutableInterfaceStub implements UrlRoutable
{
    public mixed $key = null;

    public string $slug = 'test-slug';

    /**
     * Get the value of the model's route key.
     */
    public function getRouteKey(): mixed
    {
        return $this->{$this->getRouteKeyName()};
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'key';
    }

    /**
     * Retrieve the model for a bound value.
     */
    public function resolveRouteBinding(mixed $value, ?string $field = null): ?Model
    {
        return null;
    }

    /**
     * Retrieve the child model for a bound value.
     */
    public function resolveChildRouteBinding(string $childType, mixed $value, ?string $field = null): ?Model
    {
        return null;
    }
}

class InvokableActionStub
{
    /**
     * Invoke the action.
     */
    public function __invoke(): string
    {
        return 'hello';
    }
}

class RoutingUrlGeneratorTestUser extends Model
{
    protected array $fillable = ['uuid'];
}

enum DelimitedRouteParameter: string
{
    case Pending = 'pend?ing';
}
