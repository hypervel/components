<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cookie;

use ArgumentCountError;
use Hypervel\Context\RequestContext;
use Hypervel\Cookie\CookieJar;
use Hypervel\Http\Request;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Symfony\Component\HttpFoundation\Cookie;

use function time;

enum CookieJarTestNameEnum: string
{
    case Session = 'session_id';
    case Remember = 'remember_token';
}

enum CookieJarTestNameUnitEnum
{
    case theme;
    case locale;
}

enum CookieJarTestNameIntEnum: int
{
    case Zero = 0;
    case First = 1;
}

class CookieJarTest extends TestCase
{
    use VerifiesDoubles;

    public function testCookiesAreCreatedWithProperOptions(): void
    {
        $cookie = new CookieJar;
        $cookie->setDefaultPathAndDomain('foo', 'bar');
        $c = $cookie->make('color', 'blue', 10, '/path', '/domain', true, false, false, 'lax');
        $this->assertSame('blue', $c->getValue());
        $this->assertFalse($c->isHttpOnly());
        $this->assertTrue($c->isSecure());
        $this->assertSame('/domain', $c->getDomain());
        $this->assertSame('/path', $c->getPath());
        $this->assertSame('lax', $c->getSameSite());

        $c2 = $cookie->forever('color', 'blue', '/path', '/domain', true, false, false, 'strict');
        $this->assertSame('blue', $c2->getValue());
        $this->assertFalse($c2->isHttpOnly());
        $this->assertTrue($c2->isSecure());
        $this->assertSame('/domain', $c2->getDomain());
        $this->assertSame('/path', $c2->getPath());
        $this->assertSame('strict', $c2->getSameSite());

        $c3 = $cookie->forget('color');
        $this->assertNull($c3->getValue());
        $this->assertTrue($c3->getExpiresTime() < time());
    }

    public function testCookiesAreCreatedWithProperOptionsUsingDefaultPathAndDomain(): void
    {
        $cookie = new CookieJar;
        $cookie->setDefaultPathAndDomain('/path', '/domain', true, 'lax');
        $c = $cookie->make('color', 'blue');
        $this->assertSame('blue', $c->getValue());
        $this->assertTrue($c->isSecure());
        $this->assertSame('/domain', $c->getDomain());
        $this->assertSame('/path', $c->getPath());
        $this->assertSame('lax', $c->getSameSite());
        $this->assertTrue($c->isHttpOnly());
    }

    public function testCookieDefaultsAndExplicitlyOmittedAttributes(): void
    {
        $jar = new CookieJar;
        $jar->setDefaultPathAndDomain('/', 'example.com');
        $cookie = $jar->make('theme', 'dark');
        $cookie->setSecureDefault(true);
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('lax', $cookie->getSameSite());

        $cookie = $jar->make('theme', 'dark', domain: '', sameSite: '');
        $this->assertStringNotContainsString('domain=', (string) $cookie);
        $this->assertNull($cookie->getSameSite());

        $jar->setDefaultPathAndDomain('/', 'example.com', sameSite: null);
        $this->assertNull($jar->make('theme', 'dark')->getSameSite());
    }

    public function testCookiesCanSetSecureOptionUsingDefaultPathAndDomain(): void
    {
        $cookie = new CookieJar;
        $cookie->setDefaultPathAndDomain('/path', '/domain', true, 'lax');
        $c = $cookie->make('color', 'blue', 10, null, null, false);
        $this->assertSame('blue', $c->getValue());
        $this->assertFalse($c->isSecure());
        $this->assertSame('/domain', $c->getDomain());
        $this->assertSame('/path', $c->getPath());
        $this->assertSame('lax', $c->getSameSite());
    }

    public function testQueuedCookiesWithoutName(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $cookie = new CookieJar;
        $cookie->queue($cookie->make('', 'bar'));
    }

    public function testQueuedCookiesWithInvalidParameter(): void
    {
        $this->expectException(ArgumentCountError::class);

        $cookie = new CookieJar;
        $cookie->queue('invalidCookie');
    }

    public function testQueuedCookiesWithHandlingEmptyValues(): void
    {
        $cookie = new CookieJar;
        $cookie->queue($cookie->make('foo', ''));
        $this->assertTrue($cookie->hasQueued('foo'));
        $this->assertSame('', $cookie->queued('foo')->getValue());
    }

    public function testQueuedCookiesWithRepeatedValue(): void
    {
        $cookie = new CookieJar;
        $cookie->queue($cookie->make('foo', 'newBar'));
        $this->assertTrue($cookie->hasQueued('foo'));
        $this->assertSame('newBar', $cookie->queued('foo')->getValue());

        $this->expectException(ArgumentCountError::class);
        $cookie->queue('invalidCookie');
    }

    public function testQueuedCookies(): void
    {
        $cookie = new CookieJar;
        $this->assertEmpty($cookie->getQueuedCookies());
        $this->assertFalse($cookie->hasQueued('foo'));
        $cookie->queue($cookie->make('foo', 'bar'));
        $this->assertTrue($cookie->hasQueued('foo'));
        $this->assertInstanceOf(Cookie::class, $cookie->queued('foo'));
        $cookie->queue('qu', 'ux');
        $this->assertTrue($cookie->hasQueued('qu'));
        $this->assertInstanceOf(Cookie::class, $cookie->queued('qu'));
    }

    public function testQueuedWithPath(): void
    {
        $cookieJar = new CookieJar;
        $cookieOne = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieTwo = $cookieJar->make('foo', 'rab', 0, '/');
        $cookieJar->queue($cookieOne);
        $cookieJar->queue($cookieTwo);
        $this->assertEquals($cookieOne, $cookieJar->queued('foo', null, '/path'));
        $this->assertEquals($cookieTwo, $cookieJar->queued('foo', null, '/'));
    }

    public function testQueuedWithoutPath(): void
    {
        $cookieJar = new CookieJar;
        $cookieOne = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieTwo = $cookieJar->make('foo', 'rab', 0, '/');
        $cookieJar->queue($cookieOne);
        $cookieJar->queue($cookieTwo);
        $this->assertEquals($cookieTwo, $cookieJar->queued('foo'));
    }

    public function testQueueKeepsDistinctDomainsAndReturnsTheLastMatchingCookie(): void
    {
        $jar = new CookieJar;
        $jar->queue('theme', 'old');
        $jar->queue($shared = $jar->make('theme', 'shared', domain: 'example.com'));
        $jar->queue($admin = $jar->make('theme', 'admin', path: '/admin'));
        $this->assertSame($shared, $jar->queued('theme', path: '/'));

        $jar->queue($host = $jar->make('theme', 'new', domain: ''));
        $this->assertSame($host, $jar->queued('theme'));
        $this->assertSame([$admin, $shared, $host], $jar->getQueuedCookies());

        $jar->unqueue('theme', '/');
        $this->assertSame([$admin], $jar->getQueuedCookies());
    }

    public function testQueuedReturnsTheDefaultWhenTheCookieIsNotQueued(): void
    {
        $cookieJar = new CookieJar;
        $fallback = $cookieJar->make('fallback', 'bar');
        $cookieJar->queue($cookieJar->make('foo', 'bar', 0, '/path'));

        $this->assertNull($cookieJar->queued('nonexistent'));
        $this->assertSame($fallback, $cookieJar->queued('nonexistent', $fallback));
        $this->assertSame('bar', $cookieJar->queued('nonexistent', 'bar'));
        $this->assertSame('bar', $cookieJar->queued('nonexistent', fn (): string => 'bar'));
        $this->assertSame($fallback, $cookieJar->queued('nonexistent', $fallback, '/path'));
        $this->assertSame($fallback, $cookieJar->queued('foo', $fallback, '/wrongPath'));
        $this->assertSame($default = new stdClass, $cookieJar->queued('missing', $default));
    }

    public function testQueuedResolvesADefaultClosureOnlyOnce(): void
    {
        $cookieJar = new CookieJar;
        $invocations = 0;
        $default = function () use (&$invocations): string {
            ++$invocations;

            return 'bar';
        };

        $this->assertSame('bar', $cookieJar->queued('nonexistent', $default, '/path'));
        $this->assertSame(1, $invocations);
    }

    public function testQueuedDoesNotResolveCookieNamesUsingDotNotation(): void
    {
        $cookieJar = new CookieJar;
        $cookieJar->queue($cookieJar->make('foo', 'bar', 0, 'path'));

        $this->assertNull($cookieJar->queued('foo.path'));
        $this->assertSame('fallback', $cookieJar->queued('foo.path', 'fallback'));
        $this->assertFalse($cookieJar->hasQueued('foo.path'));
    }

    public function testQueuedFindsCookieNamesContainingDots(): void
    {
        $cookieJar = new CookieJar;
        $cookie = $cookieJar->make('foo.path', 'bar');
        $cookieJar->queue($cookie);

        $this->assertSame($cookie, $cookieJar->queued('foo.path'));
        $this->assertTrue($cookieJar->hasQueued('foo.path'));
    }

    public function testHasQueued(): void
    {
        $cookieJar = new CookieJar;
        // test empty queue
        $this->assertFalse($cookieJar->hasQueued('foo'));

        $cookie = $cookieJar->make('foo', 'bar');
        $cookieJar->queue($cookie);
        $this->assertTrue($cookieJar->hasQueued('foo'));
        $this->assertFalse($cookieJar->hasQueued('nonexistent'));
    }

    public function testHasQueuedWithPath(): void
    {
        $cookieJar = new CookieJar;
        $cookieOne = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieTwo = $cookieJar->make('foo', 'rab', 0, '/');
        $cookieJar->queue($cookieOne);
        $cookieJar->queue($cookieTwo);
        $this->assertTrue($cookieJar->hasQueued('foo', '/path'));
        $this->assertTrue($cookieJar->hasQueued('foo', '/'));
        $this->assertFalse($cookieJar->hasQueued('foo', '/wrongPath'));
    }

    public function testExpire(): void
    {
        $cookieJar = new CookieJar;
        $this->assertCount(0, $cookieJar->getQueuedCookies());

        $cookieJar->expire('foobar', '/path', '/domain');

        $cookie = $cookieJar->queued('foobar');
        $this->assertSame('foobar', $cookie->getName());
        $this->assertNull($cookie->getValue());
        $this->assertSame('/path', $cookie->getPath());
        $this->assertSame('/domain', $cookie->getDomain());
        $this->assertTrue($cookie->getExpiresTime() < time());
        $this->assertCount(1, $cookieJar->getQueuedCookies());
    }

    public function testUnqueue(): void
    {
        $cookie = new CookieJar;

        $cookie->unqueue('nonexistent');
        $this->assertEmpty($cookie->getQueuedCookies());

        $cookie->queue($cookie->make('foo', 'bar'));
        $cookie->unqueue('foo');
        $this->assertEmpty($cookie->getQueuedCookies());
    }

    public function testUnqueueMultipleCookies(): void
    {
        $cookie = new CookieJar;
        $cookie->queue($cookie->make('foo', 'bar'));
        $cookie->queue($cookie->make('baz', 'qux'));
        $cookie->unqueue('foo');
        $this->assertTrue($cookie->hasQueued('baz'));
        $this->assertFalse($cookie->hasQueued('foo'));
    }

    public function testUnqueueWithPath(): void
    {
        $cookieJar = new CookieJar;
        $cookieOne = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieTwo = $cookieJar->make('foo', 'rab', 0, '/');
        $cookieJar->queue($cookieOne);
        $cookieJar->queue($cookieTwo);
        $cookieJar->unqueue('foo', '/path');
        $this->assertFalse($cookieJar->hasQueued('foo', '/path'));
        $this->assertTrue($cookieJar->hasQueued('foo', '/'));
    }

    public function testUnqueueOnlyCookieForName(): void
    {
        $cookieJar = new CookieJar;
        $cookie = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieJar->queue($cookie);
        $cookieJar->unqueue('foo', '/path');
        $this->assertEmpty($cookieJar->getQueuedCookies());
    }

    public function testCookieJarIsMacroable(): void
    {
        $cookie = new CookieJar;
        $cookie->macro('foo', function () {
            return 'bar';
        });
        $this->assertSame('bar', $cookie->foo());
    }

    public function testFlushStateClearsMacros(): void
    {
        CookieJar::macro('foo', function () {
            return 'bar';
        });

        $this->assertTrue(CookieJar::hasMacro('foo'));

        CookieJar::flushState();

        $this->assertFalse(CookieJar::hasMacro('foo'));
    }

    public function testQueueCookie(): void
    {
        $cookieJar = new CookieJar;
        $cookie = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieJar->queue($cookie);
        $this->assertEquals($cookie, $cookieJar->queued('foo', null, '/path'));
    }

    public function testQueueWithCreatingNewCookie(): void
    {
        $cookieJar = new CookieJar;
        $cookieJar->queue('foo', 'bar', 0, '/path');
        $this->assertEquals(
            new Cookie('foo', 'bar', 0, '/path'),
            $cookieJar->queued('foo', null, '/path')
        );
    }

    public function testQueueWithNamedArguments(): void
    {
        $cookieJar = new CookieJar;
        $cookieJar->queue('foo', 'bar', 60, secure: true, sameSite: 'none');
        $cookie = $cookieJar->queued('foo');

        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('none', $cookie->getSameSite());
    }

    public function testGetQueuedCookies(): void
    {
        $cookieJar = new CookieJar;
        $cookieOne = $cookieJar->make('foo', 'bar', 0, '/path');
        $cookieTwo = $cookieJar->make('foo', 'rab', 0, '/');
        $cookieThree = $cookieJar->make('oof', 'bar', 0, '/path');
        $cookieJar->queue($cookieOne);
        $cookieJar->queue($cookieTwo);
        $cookieJar->queue($cookieThree);
        $this->assertEquals(
            [$cookieOne, $cookieTwo, $cookieThree],
            $cookieJar->getQueuedCookies()
        );
    }

    public function testFlushQueuedCookies(): void
    {
        $cookieJar = new CookieJar;
        $cookieJar->queue($cookieJar->make('foo', 'bar', 0, '/path'));
        $cookieJar->queue($cookieJar->make('foo', 'rab', 0, '/'));
        $this->assertCount(2, $cookieJar->getQueuedCookies());

        $cookieJar->flushQueuedCookies();
        $this->assertEmpty($cookieJar->getQueuedCookies());
    }

    // =========================================================================
    // Hypervel-specific: has() / get() from request context
    // =========================================================================

    public function testHas(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], ['foo' => 'bar']));

        $manager = new CookieJar;

        $this->assertTrue($manager->has('foo'));
    }

    public function testGet(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], ['foo' => 'bar']));

        $manager = new CookieJar;

        $this->assertEquals('bar', $manager->get('foo'));
    }

    public function testGetReturnsNestedCookieValuesAndArrayDefaults(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], [
            'preferences' => ['theme' => 'dark'],
        ]));

        $manager = new CookieJar;

        $this->assertSame(['theme' => 'dark'], $manager->get('preferences'));
        $this->assertSame(['theme' => 'light'], $manager->get('missing', ['theme' => 'light']));
    }

    public function testGetReturnsDefaultWithoutRequestInContext(): void
    {
        $manager = new CookieJar;

        $this->assertSame('dark', $manager->get('theme', 'dark'));
    }

    // =========================================================================
    // Hypervel-specific: forever duration
    // =========================================================================

    public function testForeverUsesLaravelDuration(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->forever('remember_token', 'token123');

        $this->assertEqualsWithDelta(576000 * 60, $cookie->getExpiresTime() - time(), 5);
    }

    // =========================================================================
    // Hypervel-specific: Enum Support
    // =========================================================================

    public function testHasAcceptsStringBackedEnum(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], ['session_id' => 'abc123']));

        $manager = new CookieJar;

        $this->assertTrue($manager->has(CookieJarTestNameEnum::Session));
    }

    public function testHasAcceptsUnitEnum(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], ['theme' => 'dark']));

        $manager = new CookieJar;

        $this->assertTrue($manager->has(CookieJarTestNameUnitEnum::theme));
    }

    public function testGetAcceptsStringBackedEnum(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], ['session_id' => 'abc123']));

        $manager = new CookieJar;

        $this->assertSame('abc123', $manager->get(CookieJarTestNameEnum::Session));
    }

    public function testGetAcceptsUnitEnum(): void
    {
        RequestContext::set(Request::create('/', 'GET', [], ['theme' => 'dark']));

        $manager = new CookieJar;

        $this->assertSame('dark', $manager->get(CookieJarTestNameUnitEnum::theme));
    }

    public function testMakeAcceptsStringBackedEnum(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->make(CookieJarTestNameEnum::Session, 'abc123');

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('session_id', $cookie->getName());
        $this->assertSame('abc123', $cookie->getValue());
    }

    public function testMakeAcceptsUnitEnum(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->make(CookieJarTestNameUnitEnum::theme, 'dark');

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('theme', $cookie->getName());
        $this->assertSame('dark', $cookie->getValue());
    }

    public function testForeverAcceptsStringBackedEnum(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->forever(CookieJarTestNameEnum::Remember, 'token123');

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('remember_token', $cookie->getName());
        $this->assertSame('token123', $cookie->getValue());
    }

    public function testForeverAcceptsUnitEnum(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->forever(CookieJarTestNameUnitEnum::locale, 'en');

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('locale', $cookie->getName());
        $this->assertSame('en', $cookie->getValue());
    }

    public function testForgetAcceptsStringBackedEnum(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->forget(CookieJarTestNameEnum::Session);

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('session_id', $cookie->getName());
        $this->assertNull($cookie->getValue());
    }

    public function testForgetAcceptsUnitEnum(): void
    {
        $manager = new CookieJar;
        $cookie = $manager->forget(CookieJarTestNameUnitEnum::theme);

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('theme', $cookie->getName());
        $this->assertNull($cookie->getValue());
    }

    public function testIntegerBackedEnumNamesAreNormalizedAcrossRequestCreationAndQueuePaths(): void
    {
        $request = Double::for(Request::class, override: true)->strict();
        $request->expects('cookie')->with('0', null)->returns('request-value');
        RequestContext::set($request->instance());

        $jar = new CookieJar;

        $this->assertSame('request-value', $jar->get(CookieJarTestNameIntEnum::Zero));

        $cookie = $jar->make(CookieJarTestNameIntEnum::First, 'queued-value');
        $this->assertSame('1', $cookie->getName());

        $jar->queue($cookie);
        $this->assertTrue($jar->hasQueued(CookieJarTestNameIntEnum::First));
        $this->assertSame($cookie, $jar->queued(CookieJarTestNameIntEnum::First));

        $jar->unqueue(CookieJarTestNameIntEnum::First);
        $this->assertFalse($jar->hasQueued(CookieJarTestNameIntEnum::First));
    }

    #[TestWith(['0'])]
    #[TestWith([CookieJarTestNameIntEnum::Zero])]
    public function testIntegerBackedEnumZeroHasTheSameCreationValidityAsStringZero(CookieJarTestNameIntEnum|string $name): void
    {
        try {
            new Cookie('0', 'value');
        } catch (InvalidArgumentException) {
            $this->expectException(InvalidArgumentException::class);
        }

        $this->assertSame('0', (new CookieJar)->make($name, 'value')->getName());
    }
}
