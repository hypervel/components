<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support\SupportFacadeTest;

use Closure;
use Hypervel\Container\Attributes\Scoped;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\ReplicableContext;
use Hypervel\Engine\Channel;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Testing\Fakes\Fake;
use Hypervel\Tests\Concerns\InteractsWithExceptionTraces;
use Hypervel\Tests\TestCase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SensitiveParameter;
use stdClass;

use function Hypervel\Coroutine\parallel;
use function usleep;

class SupportFacadeTest extends TestCase
{
    use InteractsWithExceptionTraces;

    protected function setUp(): void
    {
        parent::setUp();

        Facade::clearResolvedInstances();
        FacadeStub::setFacadeApplication(null);
    }

    public function testFacadeCallsUnderlyingApplication(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new class {
            /**
             * Return the result for the facade call.
             */
            public function bar(): string
            {
                return 'baz';
            }
        }]);
        FacadeStub::setFacadeApplication($app);
        $this->assertSame('baz', FacadeStub::bar());
    }

    public function testFacadeFrameHidesArgumentsTheTargetMarksAsSensitive(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new class {
            /**
             * Fail while handling a secret.
             */
            public function bar(#[SensitiveParameter] string $secret): never
            {
                throw new RuntimeException('Failed');
            }
        }]);
        FacadeStub::setFacadeApplication($app);

        $this->assertTraceArgumentsHide('secret-value', fn () => FacadeStub::bar('secret-value'));
    }

    public function testShouldReceiveReturnsAMockeryMock(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $this->assertInstanceOf(MockInterface::class, FacadeStub::shouldReceive('foo')->once()->with('bar')->andReturn('baz')->getMock());
        $this->assertSame('baz', $app->make('foo')->foo('bar'));
    }

    public function testSpyReturnsAMockerySpy(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $this->assertInstanceOf(MockInterface::class, $spy = FacadeStub::spy());

        FacadeStub::foo();
        $spy->shouldHaveReceived('foo');
    }

    public function testShouldReceiveCanBeCalledTwice(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $this->assertInstanceOf(MockInterface::class, FacadeStub::shouldReceive('foo')->once()->with('bar')->andReturn('baz')->getMock());
        $this->assertInstanceOf(MockInterface::class, FacadeStub::shouldReceive('foo2')->once()->with('bar2')->andReturn('baz2')->getMock());
        $this->assertSame('baz', $app->make('foo')->foo('bar'));
        $this->assertSame('baz2', $app->make('foo')->foo2('bar2'));
    }

    public function testCanBeMockedWithoutUnderlyingInstance(): void
    {
        FacadeStub::expects('foo')->andReturn('bar');
        $this->assertSame('bar', FacadeStub::foo());
    }

    public function testExpectsReturnsAMockeryMockWithExpectationRequired(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $this->assertInstanceOf(MockInterface::class, FacadeStub::expects('foo')->with('bar')->andReturn('baz')->getMock());
        $this->assertSame('baz', $app->make('foo')->foo('bar'));
    }

    public function testExpectsCanBeCalledTwice(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $this->assertInstanceOf(MockInterface::class, $mock = FacadeStub::expects('foo')->with('bar')->andReturn('baz')->getMock());
        $this->assertSame($mock, FacadeStub::expects('foo2')->with('bar2')->andReturn('baz2')->getMock());
        $this->assertSame('baz', $app->make('foo')->foo('bar'));
        $this->assertSame('baz2', $app->make('foo')->foo2('bar2'));
    }

    public function testFacadeResolvesAgainAfterClearingSpecific(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => $service = new FacadeTestService]);

        // Resolve for the first time
        FacadeStub::setFacadeApplication($app);
        $this->assertSame('baz', FacadeStub::bar());

        // Clear resolved instance and resolve the second time
        FacadeStub::clearResolvedInstance();
        $this->assertSame('baz', FacadeStub::bar());

        // Clear resolved instance through parent and resolve the third time
        Facade::clearResolvedInstance('foo');
        $this->assertSame('baz', FacadeStub::bar());

        $this->assertSame(3, $service->calls);
    }

    public function testFacadeResolvesAgainAfterClearingAll(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => $service = new FacadeTestService]);

        // Resolve for the first time
        FacadeStub::setFacadeApplication($app);
        $this->assertSame('baz', FacadeStub::bar());

        // Clear all resolved instances and resolve a second time
        Facade::clearResolvedInstances();
        $this->assertSame('baz', FacadeStub::bar());

        $this->assertSame(2, $service->calls);
    }

    public function testGetFacadeApplicationReturnsSetApplication(): void
    {
        $this->assertNull(FacadeStub::getFacadeApplication());

        $app = new ApplicationStub;
        FacadeStub::setFacadeApplication($app);

        $this->assertSame($app, FacadeStub::getFacadeApplication());
    }

    public function testSetFacadeApplicationToNullClearsApp(): void
    {
        $app = new ApplicationStub;
        FacadeStub::setFacadeApplication($app);
        $this->assertSame($app, FacadeStub::getFacadeApplication());

        FacadeStub::setFacadeApplication(null);
        $this->assertNull(FacadeStub::getFacadeApplication());
    }

    public function testSwapSetsInstanceOnApp(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $replacement = new stdClass;
        FacadeStub::swap($replacement);

        $this->assertSame($replacement, $app->make('foo'));
        $this->assertSame($replacement, FacadeStub::getFacadeRoot());
    }

    public function testSwapWorksWithoutApp(): void
    {
        // swap() should not throw when $app is null
        FacadeStub::setFacadeApplication(null);
        $replacement = new FacadeTestService;

        FacadeStub::swap($replacement);

        $this->assertSame('baz', FacadeStub::bar());
        $this->assertSame(1, $replacement->calls);
    }

    public function testFacadeReturnsNullWhenAppNotSet(): void
    {
        FacadeStub::setFacadeApplication(null);
        Facade::clearResolvedInstances();

        $this->assertNull(FacadeStub::getFacadeRoot());
    }

    public function testIsFakeReturnsTrueForFakeInstance(): void
    {
        $fake = new FakeStub;
        FacadeStub::swap($fake);

        $this->assertTrue(FacadeStub::isFake());
    }

    public function testIsFakeReturnsFalseForNonFakeInstance(): void
    {
        $app = new ApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        $this->assertFalse(FacadeStub::isFake());
    }

    #[DataProvider('scopedBindings')]
    public function testScopedFacadeResolvesWithinEachCoroutine(Closure $register): void
    {
        $app = new Container;
        $register($app);
        FacadeStub::setFacadeApplication($app);

        $resolve = function (): object {
            $instance = FacadeStub::getFacadeRoot();
            usleep(1000);
            $this->assertSame($instance, FacadeStub::getFacadeRoot());

            return $instance;
        };

        [$first, $second] = parallel([$resolve, $resolve]);

        $this->assertNotSame($first, $second);

        $app->bind('foo', static fn (): stdClass => new stdClass);
        FacadeStub::clearResolvedInstance();

        $this->assertSame(FacadeStub::getFacadeRoot(), FacadeStub::getFacadeRoot());
    }

    /**
     * Provide bindings that resolve to scoped services.
     */
    public static function scopedBindings(): iterable
    {
        yield 'direct' => [static function (Container $app): void {
            $app->scoped('foo', static fn (): stdClass => new stdClass);
        }];

        yield 'concrete delegate' => [static function (Container $app): void {
            $app->scoped(stdClass::class);
            $app->bind('foo', stdClass::class);
        }];

        yield 'contract delegate' => [static function (Container $app): void {
            $app->scoped(ScopedServiceContract::class, ScopedService::class);
            $app->bind('foo', ScopedServiceContract::class);
        }];

        yield 'attribute delegate' => [static function (Container $app): void {
            $app->bind('foo', ScopedService::class);
        }];

        yield 'factory delegate' => [static function (Container $app): void {
            $app->scoped(stdClass::class);
            $app->bind('foo', static fn (Container $container): stdClass => $container->make(stdClass::class));
        }];
    }

    public function testFacadeKeepsReplicatedScopedObjectsInTheirCopiedContexts(): void
    {
        $app = new Container;
        $app->scoped(ReplicatedService::class);
        $app->bind('foo', ReplicatedService::class);
        FacadeStub::setFacadeApplication($app);
        $parent = $app->make(ReplicatedService::class);

        [$first, $second] = parallel([
            fn () => FacadeStub::getFacadeRoot(),
            fn () => FacadeStub::getFacadeRoot(),
        ], copyContext: true);

        $this->assertNotSame($parent, $first);
        $this->assertNotSame($first, $second);
        $this->assertSame($parent, FacadeStub::getFacadeRoot());

        $app->bind('foo', static fn (): stdClass => new stdClass);
        Facade::clearResolvedInstances();

        $this->assertSame(FacadeStub::getFacadeRoot(), FacadeStub::getFacadeRoot());
    }

    public function testFacadeKeepsEachCoroutinesSelectionFromABoundFactory(): void
    {
        $app = new Container;
        $app->singleton('first', static fn (): stdClass => new stdClass);
        $app->singleton('second', static fn (): stdClass => new stdClass);
        $app->bind('foo', static fn (Container $app): stdClass => $app->make(CoroutineContext::get('facade_test.selection')));
        FacadeStub::setFacadeApplication($app);

        $resolve = static function (string $selection): array {
            CoroutineContext::set('facade_test.selection', $selection);
            $root = FacadeStub::getFacadeRoot();
            usleep(1000);

            return [$root, FacadeStub::getFacadeRoot()];
        };

        [[$first, $firstAgain], [$second, $secondAgain]] = parallel([
            static fn (): array => $resolve('first'),
            static fn (): array => $resolve('second'),
        ]);

        $this->assertSame($app->make('first'), $first);
        $this->assertSame($first, $firstAgain);
        $this->assertSame($app->make('second'), $second);
        $this->assertSame($second, $secondAgain);
    }

    public function testCopiedChildCoroutineResolvesItsOwnFacadeRoot(): void
    {
        $app = new Container;
        $app->bind('foo', static fn (): stdClass => new stdClass);
        FacadeStub::setFacadeApplication($app);
        $parent = FacadeStub::getFacadeRoot();

        [$child] = parallel([static fn (): stdClass => FacadeStub::getFacadeRoot()], copyContext: true);

        $this->assertNotSame($parent, $child);
        $this->assertSame($parent, FacadeStub::getFacadeRoot());
    }

    #[DataProvider('facadeClears')]
    public function testClearingFacadeRootsResolvesAgainInLiveCoroutines(Closure $clear): void
    {
        $app = new Container;
        $app->bind('foo', static fn (): stdClass => new stdClass);
        FacadeStub::setFacadeApplication($app);

        // Both coroutines resolve before the clear and resolve again only after it. A bounded wait keeps a failure
        // in one coroutine from leaving the others waiting.
        $resolved = new Channel(2);
        $cleared = new Channel(2);

        $resolve = function () use ($resolved, $cleared): array {
            $before = FacadeStub::getFacadeRoot();
            $resolved->push(true);
            $this->assertTrue($cleared->pop(5.0));

            return [$before, FacadeStub::getFacadeRoot()];
        };

        [[$firstBefore, $firstAfter], [$secondBefore, $secondAfter]] = parallel([
            $resolve,
            $resolve,
            function () use ($clear, $resolved, $cleared): void {
                $this->assertTrue($resolved->pop(5.0));
                $this->assertTrue($resolved->pop(5.0));
                $clear();
                $cleared->push(true);
                $cleared->push(true);
            },
        ]);

        $this->assertNotSame($firstBefore, $firstAfter);
        $this->assertNotSame($secondBefore, $secondAfter);
    }

    /**
     * Provide the ways to clear resolved facade roots.
     */
    public static function facadeClears(): iterable
    {
        yield 'one accessor' => [static function (): void {
            FacadeStub::clearResolvedInstance();
        }];

        yield 'all accessors' => [static function (): void {
            Facade::clearResolvedInstances();
        }];
    }

    public function testUncachedFacadeIgnoresTheCoroutineRootOfACachedFacade(): void
    {
        $app = new Container;
        $app->bind('foo', static fn (): stdClass => new stdClass);
        FacadeStub::setFacadeApplication($app);

        $cached = FacadeStub::getFacadeRoot();
        $uncached = UncachedFooFacadeStub::getFacadeRoot();

        $this->assertNotSame($cached, $uncached);
        $this->assertNotSame($uncached, UncachedFooFacadeStub::getFacadeRoot());
        $this->assertSame($cached, FacadeStub::getFacadeRoot());
    }

    public function testCachedFacadeResolvesOnce(): void
    {
        $app = new CountingApplicationStub;
        $app->setInstances(['foo' => new stdClass]);
        FacadeStub::setFacadeApplication($app);

        FacadeStub::getFacadeRoot();
        FacadeStub::getFacadeRoot();

        $this->assertSame(1, $app->makeCount);
    }

    public function testUncachedFacadeResolvesEachTime(): void
    {
        $app = new CountingApplicationStub;
        $app->setInstances(['uncached' => new stdClass]);
        UncachedFacadeStub::setFacadeApplication($app);

        UncachedFacadeStub::getFacadeRoot();
        UncachedFacadeStub::getFacadeRoot();

        // The container should be queried twice since $cached = false.
        $this->assertSame(2, $app->makeCount);
    }
}

class FacadeStub extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'foo';
    }
}

interface ScopedServiceContract
{
}

#[Scoped]
class ScopedService implements ScopedServiceContract
{
}

class ReplicatedService implements ReplicableContext
{
    /**
     * Copy the scoped service for a child coroutine.
     */
    public function replicate(): static
    {
        return clone $this;
    }
}

class ApplicationStub extends Container
{
    /**
     * Register the facade's backing instances.
     */
    public function setInstances(array $instances): void
    {
        foreach ($instances as $key => $instance) {
            $this->instance($key, $instance);
        }
    }
}

class FakeStub implements Fake
{
}

class UncachedFacadeStub extends Facade
{
    protected static bool $cached = false;

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'uncached';
    }
}

class UncachedFooFacadeStub extends FacadeStub
{
    protected static bool $cached = false;
}

class CountingApplicationStub extends ApplicationStub
{
    public int $makeCount = 0;

    /**
     * Resolve an instance and count the resolution.
     */
    public function make(string $abstract, array $parameters = []): mixed
    {
        ++$this->makeCount;

        return parent::make($abstract, $parameters);
    }
}

class FacadeTestService
{
    public int $calls = 0;

    /**
     * Count the call and return the facade result.
     */
    public function bar(): string
    {
        ++$this->calls;

        return 'baz';
    }
}
