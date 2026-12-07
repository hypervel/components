<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\FoundationHelpersTest;

use Carbon\CarbonImmutable as BaseCarbonImmutable;
use DateTimeZone;
use Hypervel\Broadcasting\FakePendingBroadcast;
use Hypervel\Broadcasting\PendingBroadcast;
use Hypervel\Cache\CacheManager;
use Hypervel\Container\Container;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\Request;
use Hypervel\Log\LogManager;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function sprintf;

enum StringEnum: string
{
    case Utc = 'UTC';
    case NewYork = 'America/New_York';
}

enum IntEnum: int
{
    case One = 1;
    case Two = 2;
}

enum UnitEnum
{
    case UTC;
    case EST;
}

class FoundationHelpersTest extends TestCase
{
    use VerifiesDoubles;

    public function testAppPathUsesTheConfiguredApplicationDirectory(): void
    {
        $this->assertSame($this->app->basePath('app'), app_path());
        $this->assertSame($this->app->basePath('app/Models'), app_path('Models'));

        $path = $this->app->basePath('custom-app');
        $this->app->useAppPath($path);

        $this->assertSame($path, app_path());
        $this->assertSame($path . '/Models', app_path('Models'));
    }

    public function testAppPathUsesBasePathBeforeApplicationBootstrap(): void
    {
        Container::setInstance(new Container);

        try {
            $this->assertSame(BASE_PATH . '/app', app_path());
            $this->assertSame(BASE_PATH . '/app/Models', app_path('Models'));
        } finally {
            Container::setInstance($this->app);
        }
    }

    public function testNowReturnsCarbonImmutableByDefault(): void
    {
        $result = now();

        $this->assertSame(CarbonImmutable::class, $result::class);
    }

    public function testNowUsesTheConfiguredImmutableClass(): void
    {
        Date::use(BaseCarbonImmutable::class);

        $this->assertSame(BaseCarbonImmutable::class, now()::class);
    }

    public function testNowWithStringTimezone(): void
    {
        $result = now('America/New_York');

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('America/New_York', $result->timezone->getName());
    }

    public function testNowWithDateTimeZone(): void
    {
        $tz = new DateTimeZone('America/New_York');
        $result = now($tz);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('America/New_York', $result->timezone->getName());
    }

    public function testNowWithStringBackedEnum(): void
    {
        $result = now(StringEnum::NewYork);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('America/New_York', $result->timezone->getName());
    }

    public function testNowWithUnitEnum(): void
    {
        $result = now(UnitEnum::UTC);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('UTC', $result->timezone->getName());
    }

    public function testNowWithIntBackedEnum(): void
    {
        // Int-backed enum returns int, Carbon interprets as UTC offset
        $result = now(IntEnum::One);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('+01:00', $result->timezone->getName());
    }

    public function testNowWithNull(): void
    {
        $result = now(null);

        $this->assertSame(CarbonImmutable::class, $result::class);
    }

    public function testTodayReturnsCarbonImmutableByDefault(): void
    {
        $result = today();

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('00:00:00', $result->format('H:i:s'));
    }

    public function testTodayUsesTheConfiguredImmutableClass(): void
    {
        Date::use(BaseCarbonImmutable::class);

        $this->assertSame(BaseCarbonImmutable::class, today()::class);
    }

    public function testTodayWithStringTimezone(): void
    {
        $result = today('America/New_York');

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('America/New_York', $result->timezone->getName());
        $this->assertEquals('00:00:00', $result->format('H:i:s'));
    }

    public function testTodayWithDateTimeZone(): void
    {
        $tz = new DateTimeZone('America/New_York');
        $result = today($tz);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('America/New_York', $result->timezone->getName());
    }

    public function testTodayWithStringBackedEnum(): void
    {
        $result = today(StringEnum::NewYork);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('America/New_York', $result->timezone->getName());
    }

    public function testTodayWithUnitEnum(): void
    {
        $result = today(UnitEnum::UTC);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('UTC', $result->timezone->getName());
    }

    public function testTodayWithIntBackedEnum(): void
    {
        // Int-backed enum returns int, Carbon interprets as UTC offset
        $result = today(IntEnum::One);

        $this->assertSame(CarbonImmutable::class, $result::class);
        $this->assertEquals('+01:00', $result->timezone->getName());
    }

    public function testTodayWithNull(): void
    {
        $result = today(null);

        $this->assertSame(CarbonImmutable::class, $result::class);
    }

    public function testCache(): void
    {
        $this->freezeTime();

        // cache() returns the CacheManager
        $this->assertInstanceOf(CacheManager::class, cache());

        // cache(['foo' => 'bar'], 1) puts
        cache(['foo' => 'bar'], 1);
        $this->assertSame('bar', $this->app->make('cache')->get('foo'));

        // cache('foo') gets
        $this->assertSame('bar', cache('foo'));

        // cache('foo', null) gets with null default
        $this->assertSame('bar', cache('foo', null));

        // cache('baz', 'default') gets with default
        $this->assertSame('default', cache('baz', 'default'));

        // cache(['foo' => 'bar'], 1) expires after one second
        $this->travel(1)->second();
        $this->assertNull(cache('foo'));
    }

    public function testSessionAcceptsEnumKeys(): void
    {
        session(['America/New_York' => 'string-backed', 1 => 'integer-backed', 'UTC' => 'unit']);

        $this->assertSame('string-backed', session(StringEnum::NewYork));
        $this->assertSame('integer-backed', session(IntEnum::One));
        $this->assertSame('unit', session(UnitEnum::UTC));
        $this->assertSame('default', session(UnitEnum::EST, 'default'));
    }

    public function testCookieAcceptsEnumName(): void
    {
        $cookie = cookie(UnitEnum::UTC, 'value');

        $this->assertSame('UTC', $cookie->getName());
        $this->assertSame('value', $cookie->getValue());
    }

    public function testOldReturnsNonStringInput(): void
    {
        $session = $this->app->make('session')->driver();
        $session->flashInput(['quantity' => 3]);
        $request = Request::create('/');
        $request->setHypervelSession($session);
        RequestContext::set($request);

        $this->assertSame(3, old('quantity'));
    }

    public function testInfoWritesToTheLogger(): void
    {
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('info')->with('User login attempt failed.', ['id' => 1]);
        $this->app->instance(LoggerInterface::class, $logger);

        info('User login attempt failed.', ['id' => 1]);
    }

    public function testInfoAddsTheCallerLocationToTheContext(): void
    {
        $loggedContext = null;
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('info')->with('Cache warmed.', Argument::capture($loggedContext));
        $this->app->instance(LoggerInterface::class, $logger);

        info('Cache warmed.', ['id' => 1], callerLocation: true);
        $line = __LINE__ - 1;

        $this->assertSame(['id' => 1, 'caller_location' => __FILE__ . ':' . $line], $loggedContext);
    }

    public function testLogsResolvesAChannelNamedZero(): void
    {
        $manager = Double::for(LogManager::class)->strict();
        $logger = Double::for(LoggerInterface::class)->strict();
        $manager->expects('driver')->with('0')->returns($logger);
        $this->app->instance('log', $manager);

        $this->assertSame($logger, logs('0'));
        $this->assertSame($manager, logs());
    }

    public function testEvents(): void
    {
        $this->app->make('events')->listen('a', fn (string $payload): ?string => $payload === 'b' ? 'foo' : null);

        $this->assertSame('foo', event('a', 'b', true));
    }

    public function testEventHelperReturnsArrayForNormalDispatch(): void
    {
        Event::listen('test.event', function () {
            return 'response';
        });

        $result = event('test.event');

        $this->assertIsArray($result);
        $this->assertSame(['response'], $result);
    }

    public function testEventHelperReturnsNonArrayForHaltedDispatch(): void
    {
        Event::listen('test.halted', function () {
            return 42;
        });

        $result = event('test.halted', [], true);

        $this->assertSame(42, $result);
    }

    public function testEventHelperReturnsNullWhenNoListenersAndHalted(): void
    {
        $result = event('test.no-listeners', [], true);

        $this->assertNull($result);
    }

    public function testEventHelperReturnsEmptyArrayWhenNoListeners(): void
    {
        $result = event('test.no-listeners');

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    // REMOVED: Mix helper tests; Hypervel uses Vite instead of Laravel Mix.

    public function testAbortReceivesCodeAsSymfonyResponseInstance(): void
    {
        try {
            abort($code = new SymfonyResponse);

            $this->fail(
                sprintf('abort function must throw %s when receiving code as Symfony Response instance.', HttpResponseException::class)
            );
        } catch (HttpResponseException $exception) {
            $this->assertSame($code, $exception->getResponse());
        }
    }

    public function testAbortReceivesCodeAsResponsableImplementation(): void
    {
        $request = \Hypervel\Http\Request::create('/');
        RequestContext::set($request);

        try {
            abort($code = new class implements Responsable {
                public ?\Hypervel\Http\Request $request = null;

                public function toResponse(\Hypervel\Http\Request $request): SymfonyResponse
                {
                    $this->request = $request;

                    return new SymfonyResponse;
                }
            });

            $this->fail(
                sprintf('abort function must throw %s when receiving code as Responsable implementation.', HttpResponseException::class)
            );
        } catch (HttpResponseException) {
            $this->assertSame($request, $code->request);
        }
    }

    public function testAbortReceivesCodeAsInteger(): void
    {
        try {
            abort(400, 'Bad request', ['X-FOO' => 'BAR']);
            $this->fail('abort() should throw an HttpException.');
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertSame('Bad request', $e->getMessage());
            $this->assertSame(['X-FOO' => 'BAR'], $e->getHeaders());
        }
    }

    public function testBroadcastIfReturnsFakeOnFalse(): void
    {
        $this->assertInstanceOf(FakePendingBroadcast::class, broadcast_if(false, 'foo'));
    }

    public function testBroadcastIfReturnsRealBroadcastOnTrue(): void
    {
        $result = broadcast_if(true, new stdClass);

        $this->assertInstanceOf(PendingBroadcast::class, $result);
        $this->assertNotInstanceOf(FakePendingBroadcast::class, $result);
    }

    public function testBroadcastIfEvaluatesEventLazily(): void
    {
        $evaluated = false;

        broadcast_if(false, function () use (&$evaluated) {
            $evaluated = true;
            return new stdClass;
        });

        $this->assertFalse($evaluated, 'Event closure should not be evaluated when condition is false');
    }

    public function testBroadcastUnlessReturnsFakeOnTrue(): void
    {
        $this->assertInstanceOf(FakePendingBroadcast::class, broadcast_unless(true, 'foo'));
    }

    public function testBroadcastUnlessReturnsRealBroadcastOnFalse(): void
    {
        $result = broadcast_unless(false, new stdClass);

        $this->assertInstanceOf(PendingBroadcast::class, $result);
        $this->assertNotInstanceOf(FakePendingBroadcast::class, $result);
    }

    public function testFakePendingBroadcastMethodsAreNoOps(): void
    {
        $fake = new FakePendingBroadcast;

        $this->assertSame($fake, $fake->via('pusher'));
        $this->assertSame($fake, $fake->toOthers());
    }

    public function testDeferReturnsDeferredCallbackWhenCallbackProvided(): void
    {
        $deferred = defer(fn () => null);

        $this->assertInstanceOf(DeferredCallback::class, $deferred);
    }

    public function testDeferReturnsCollectionWhenCallbackIsNull(): void
    {
        $this->assertInstanceOf(DeferredCallbackCollection::class, defer());
    }

    public function testDeferWithoutNameQueuesCallbackUntilCollectionInvoked(): void
    {
        $executed = false;
        defer(function () use (&$executed) {
            $executed = true;
        });

        $this->assertFalse($executed);

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertTrue($executed);
    }

    public function testDeferWithNameDeduplicatesCallbacksWhenCollectionInvoked(): void
    {
        $results = [];

        defer(function () use (&$results) {
            $results[] = 'first';
        }, 'sync-metrics');

        defer(function () use (&$results) {
            $results[] = 'second';
        }, 'sync-metrics');

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(['second'], $results);
    }

    public function testDeferWithDifferentNamesRunsBothWhenCollectionInvoked(): void
    {
        $results = [];

        defer(function () use (&$results) {
            $results[] = 'foo';
        }, 'foo');

        defer(function () use (&$results) {
            $results[] = 'bar';
        }, 'bar');

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(['foo', 'bar'], $results);
    }

    public function testDeferWithNamedAndUnnamedBothExecuteWhenCollectionInvoked(): void
    {
        $results = [];

        defer(function () use (&$results) {
            $results[] = 'unnamed';
        });

        defer(function () use (&$results) {
            $results[] = 'named';
        }, 'my-name');

        $this->app->make(DeferredCallbackCollection::class)->invoke();

        $this->assertSame(['unnamed', 'named'], $results);
    }

    public function testDeferStoresAlwaysFlag(): void
    {
        $deferred = defer(fn () => null, always: true);

        $this->assertTrue($deferred->always);
    }
}
