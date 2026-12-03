<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\FoundationApplicationTest;

use Hypervel\Config\Repository;
use Hypervel\Contracts\Auth\PasswordBroker;
use Hypervel\Contracts\Auth\PasswordBrokerFactory;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Contracts\Translation\Translator as TranslatorContract;
use Hypervel\Events\Dispatcher as EventDispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\BootProviders;
use Hypervel\Foundation\Bootstrap\LoadConfiguration;
use Hypervel\Foundation\Bootstrap\LoadEnvironmentVariables;
use Hypervel\Foundation\Bootstrap\RegisterFacades;
use Hypervel\Foundation\Events\LocaleUpdated;
use Hypervel\Foundation\Http\Kernel as HttpKernel;
use Hypervel\Foundation\PackageManifest;
use Hypervel\Log\LogManager;
use Hypervel\Support\Facades\Log;
use Hypervel\Support\ServiceProvider;
use Hypervel\Support\Testing\Fakes\EventFake;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

use function Hypervel\Coroutine\parallel;

class FoundationApplicationTest extends TestCase
{
    use VerifiesDoubles;

    protected ?string $namespaceApplicationPath = null;

    protected ?string $cacheApplicationPath = null;

    protected function tearDown(): void
    {
        try {
            if ($this->namespaceApplicationPath !== null) {
                (new Filesystem)->deleteDirectory($this->namespaceApplicationPath);
            }

            if ($this->cacheApplicationPath !== null) {
                (new Filesystem)->deleteDirectory($this->cacheApplicationPath);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testSetLocaleSetsLocaleAndFiresLocaleChangedEvent(): void
    {
        $events = new EventFake(new EventDispatcher);
        $translator = Double::for(TranslatorContract::class)->strict();
        $translator->expects('getLocale')->returns('bar')->ordered();
        $translator->expects('setLocale')->with('foo')->ordered()->resolves(function () use ($events): void {
            $events->assertNothingDispatched();
        });
        $config = new Repository(['app' => ['locale' => 'en']]);

        $app = new Application;
        $app->singleton('translator', fn (): TranslatorContract => $translator);
        $app->singleton('events', fn (): DispatcherContract => $events);
        $app->instance('config', $config);

        $app->setLocale('foo');

        // REMOVED: Effective current locale is request-local and does not mutate worker-shared config.
        $this->assertSame('en', $config->string('app.locale'));

        $events->assertDispatchedOnce(LocaleUpdated::class);
        $events->assertDispatched(LocaleUpdated::class, function (LocaleUpdated $event): bool {
            return $event->locale === 'foo' && $event->previousLocale === 'bar';
        });
    }

    public function testSetLocaleDoesNotDispatchWhenLocaleEventHasNoListeners(): void
    {
        $translator = Double::for(TranslatorContract::class)->strict();
        $translator->expects('getLocale')->returns('bar');
        $translator->expects('setLocale')->with('foo');
        $events = Double::for(DispatcherContract::class)->strict();
        $events->expects('hasListeners')->with(LocaleUpdated::class)->returns(false);
        $events->expects('dispatch')->never();

        $app = new Application;
        $app->singleton('translator', fn (): TranslatorContract => $translator);
        $app->singleton('events', fn (): DispatcherContract => $events);

        $app->setLocale('foo');
    }

    public function testSetFallbackLocaleSetsTranslatorFallback(): void
    {
        $translator = Double::for(TranslatorContract::class)->strict();
        $translator->expects('setFallback')->with('fr');
        $config = new Repository(['app' => ['fallback_locale' => 'en']]);

        $app = new Application;
        $app->singleton('translator', fn (): TranslatorContract => $translator);
        $app->instance('config', $config);

        $app->setFallbackLocale('fr');

        // REMOVED: The effective fallback belongs to the worker-shared Translator after boot.
        $this->assertSame('en', $config->string('app.fallback_locale'));
    }

    public function testLoggerInterfaceResolvesAfterFacadesAreRegisteredBeforeConfiguredProviders(): void
    {
        $app = new Application;
        $app->singleton('config', fn (): Repository => new Repository([
            'app' => [
                'aliases' => [
                    'Log' => Log::class,
                ],
            ],
        ]));

        $manifest = Double::for(PackageManifest::class)->strict();
        $manifest->expects('aliases')->returns([]);
        $app->singleton(PackageManifest::class, fn (): PackageManifest => $manifest);

        (new RegisterFacades)->bootstrap($app);

        $logger = $app->make(LoggerInterface::class);

        $this->assertInstanceOf(LoggerInterface::class, $logger);
        $this->assertInstanceOf(LogManager::class, $logger);
        $this->assertNotInstanceOf(Log::class, $logger);
    }

    public function testGetLocaleReadsFromTranslator(): void
    {
        $translator = Double::for(TranslatorContract::class)->strict();
        $translator->expects('getLocale')->returns('en');

        $app = new Application;
        $app->singleton('translator', fn (): TranslatorContract => $translator);

        $this->assertSame('en', $app->getLocale());
    }

    public function testGetFallbackLocaleReadsFromTranslator(): void
    {
        $translator = Double::for(TranslatorContract::class)->strict();
        $translator->expects('getFallback')->returns('en');

        $app = new Application;
        $app->singleton('translator', fn (): TranslatorContract => $translator);

        $this->assertSame('en', $app->getFallbackLocale());
    }

    public function testServiceProvidersAreCorrectlyRegistered(): void
    {
        $app = new Application;
        $provider = new ApplicationBasicServiceProviderStub($app);
        $app->register($provider);

        $this->assertArrayHasKey(get_class($provider), $app->getLoadedProviders());
    }

    public function testClassesAreBoundWhenServiceProviderIsRegistered(): void
    {
        $app = new Application;
        $app->register($provider = new class($app) extends ServiceProvider {
            public $bindings = [
                AbstractClass::class => ConcreteClass::class,
            ];
        });

        $this->assertArrayHasKey(get_class($provider), $app->getLoadedProviders());

        $instance = $app->make(AbstractClass::class);

        $this->assertInstanceOf(ConcreteClass::class, $instance);
        $this->assertNotSame($instance, $app->make(AbstractClass::class));
    }

    public function testSingletonsAreCreatedWhenServiceProviderIsRegistered(): void
    {
        $app = new Application;
        $app->register($provider = new class($app) extends ServiceProvider {
            public $singletons = [
                NonContractBackedClass::class,
                AbstractClass::class => ConcreteClass::class,
            ];
        });

        $this->assertArrayHasKey(get_class($provider), $app->getLoadedProviders());

        $instance = $app->make(AbstractClass::class);

        $this->assertInstanceOf(ConcreteClass::class, $instance);
        $this->assertSame($instance, $app->make(AbstractClass::class));

        $instance = $app->make(NonContractBackedClass::class);

        $this->assertInstanceOf(NonContractBackedClass::class, $instance);
        $this->assertSame($instance, $app->make(NonContractBackedClass::class));
    }

    public function testServiceProvidersAreCorrectlyRegisteredWhenRegisterMethodIsNotFilled(): void
    {
        $app = new Application;
        $provider = new class($app) extends ServiceProvider {};
        $app->register($provider);

        $this->assertArrayHasKey(get_class($provider), $app->getLoadedProviders());
    }

    public function testServiceProvidersCouldBeLoaded(): void
    {
        $app = new Application;
        $provider = new class($app) extends ServiceProvider {};
        $app->register($provider);

        $this->assertTrue($app->providerIsLoaded(get_class($provider)));
        $this->assertFalse($app->providerIsLoaded(ApplicationBasicServiceProviderStub::class));
    }

    public function testDisabledServiceProviderIsNotRegisteredOrTracked(): void
    {
        $app = new Application;
        $app->register($provider = new ApplicationDisabledServiceProviderStub($app));

        $this->assertArrayNotHasKey(get_class($provider), $app->getLoadedProviders());
        $this->assertFalse($app->providerIsLoaded(get_class($provider)));
        $this->assertNull($app->getProvider(get_class($provider)));
        $this->assertSame([], $app->getProviders(get_class($provider)));
    }

    public function testDisabledServiceProviderBindingsArrayIsSkipped(): void
    {
        $app = new Application;
        $app->register(new class($app) extends ServiceProvider {
            public $bindings = [
                AbstractClass::class => ConcreteClass::class,
            ];

            public function isEnabled(): bool
            {
                return false;
            }
        });

        $this->assertFalse($app->bound(AbstractClass::class));
    }

    public function testDisabledServiceProviderSingletonsArrayIsSkipped(): void
    {
        $app = new Application;
        $app->register(new class($app) extends ServiceProvider {
            public $singletons = [
                AbstractClass::class => ConcreteClass::class,
            ];

            public function isEnabled(): bool
            {
                return false;
            }
        });

        $this->assertFalse($app->bound(AbstractClass::class));
    }

    public function testDisabledServiceProviderIsNotBootedWhenAppAlreadyBooted(): void
    {
        $app = new Application;
        $app->boot();

        // boot() throws if called — passing the late-register branch without
        // the isEnabled() check would call bootProvider() and trigger it.
        $app->register(new ApplicationDisabledServiceProviderStub($app));

        $this->assertTrue($app->isBooted());
    }

    // REMOVED: Deferred-provider tests; providers register once when the worker boots.

    public function testEnvironment(): void
    {
        $app = new Application;
        $app->instance('env', 'foo');

        $this->assertSame('foo', $app->environment());

        $this->assertTrue($app->environment('foo'));
        $this->assertTrue($app->environment('f*'));
        $this->assertTrue($app->environment('foo', 'bar'));
        $this->assertTrue($app->environment(['foo', 'bar']));
        $this->assertTrue($app->environment(environments: 'foo'));
        $this->assertTrue($app->environment(environments: ['qux', 'foo']));

        $this->assertFalse($app->environment('qux'));
        $this->assertFalse($app->environment('q*'));
        $this->assertFalse($app->environment('qux', 'bar'));
        $this->assertFalse($app->environment(['qux', 'bar']));
    }

    public function testEnvironmentWithEnums(): void
    {
        $app = new Application;
        $app->instance('env', 'staging');

        $this->assertTrue($app->environment(ApplicationTestEnvironment::Staging));
        $this->assertTrue($app->environment(ApplicationTestEnvironment::Local, ApplicationTestEnvironment::Staging));
        $this->assertTrue($app->environment([ApplicationTestEnvironment::Local, ApplicationTestEnvironment::Staging]));
        $this->assertTrue($app->environment(['local', ApplicationTestEnvironment::Staging]));
        $this->assertTrue($app->environment(ApplicationTestUnitEnvironment::staging));

        $this->assertFalse($app->environment(ApplicationTestEnvironment::Local));
        $this->assertFalse($app->environment([ApplicationTestEnvironment::Local, 'production']));
    }

    public function testEnvironmentHelpers(): void
    {
        $local = new Application;
        $local->instance('env', 'local');

        $this->assertTrue($local->isLocal());
        $this->assertFalse($local->isProduction());
        $this->assertFalse($local->runningUnitTests());

        $production = new Application;
        $production->instance('env', 'production');

        $this->assertTrue($production->isProduction());
        $this->assertFalse($production->isLocal());
        $this->assertFalse($production->runningUnitTests());

        $testing = new Application;
        $testing->instance('env', 'testing');

        $this->assertTrue($testing->runningUnitTests());
        $this->assertFalse($testing->isLocal());
        $this->assertFalse($testing->isProduction());
    }

    public function testDebugHelper(): void
    {
        $debugOff = new Application;
        $debugOff->instance('config', new Repository(['app' => ['debug' => false]]));

        $this->assertFalse($debugOff->hasDebugModeEnabled());

        $debugOn = new Application;
        $debugOn->instance('config', new Repository(['app' => ['debug' => true]]));

        $this->assertTrue($debugOn->hasDebugModeEnabled());
    }

    public function testBeforeBootstrappingAddsClosure(): void
    {
        $app = new Application;
        $eventDispatcher = new EventDispatcher($app);
        $app->instance('events', $eventDispatcher);

        $closure = function () {};
        $app->beforeBootstrapping(RegisterFacades::class, $closure);
        $this->assertArrayHasKey(0, $app->make('events')->getListeners('bootstrapping: Hypervel\Foundation\Bootstrap\RegisterFacades'));
    }

    public function testAfterBootstrappingAddsClosure(): void
    {
        $app = new Application;
        $eventDispatcher = new EventDispatcher($app);
        $app->instance('events', $eventDispatcher);

        $closure = function () {};
        $app->afterBootstrapping(RegisterFacades::class, $closure);
        $this->assertArrayHasKey(0, $app->make('events')->getListeners('bootstrapped: Hypervel\Foundation\Bootstrap\RegisterFacades'));
    }

    public function testTerminationTests(): void
    {
        $app = new Application;

        $result = [];
        $callback1 = function () use (&$result) {
            $result[] = 1;
        };

        $callback2 = function () use (&$result) {
            $result[] = 2;
        };

        $callback3 = function () use (&$result) {
            $result[] = 3;
        };

        $app->terminating($callback1);
        $app->terminating($callback2);
        $app->terminating($callback3);

        $app->terminate();

        $this->assertEquals([1, 2, 3], $result);
    }

    public function testTerminationCallbacksAreExhaustiveAndPreserveTheFirstFailure(): void
    {
        $app = new Application;
        $called = [];
        $firstFailure = new RuntimeException('first failure');

        $app->terminating(function () use (&$called, $firstFailure): void {
            $called[] = 'first';

            throw $firstFailure;
        });
        $app->terminating(function () use (&$called): void {
            $called[] = 'second';
        });

        try {
            $app->terminate();
            $this->fail('Expected the first termination failure to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($firstFailure, $exception);
        }

        $this->assertSame(['first', 'second'], $called);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminationCancellationSupersedesAnEarlierFailureAndStopsLaterCallbacks(bool $throwingCleanup): void
    {
        $app = new Application;
        $called = [];
        $cancellation = new CanceledException('canceled');
        $cancellation = $throwingCleanup ? new RuntimeException('cleanup failed', 0, $cancellation) : $cancellation;

        $app->terminating(function () use (&$called): void {
            $called[] = 'first';

            throw new RuntimeException('first failure');
        });
        $app->terminating(function () use (&$called, $cancellation): void {
            $called[] = 'cancelling';

            throw $cancellation;
        });
        $app->terminating(function () use (&$called): void {
            $called[] = 'later';
        });

        try {
            $app->terminate();
            $this->fail('Expected application termination to preserve cancellation.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }

        $this->assertSame(['first', 'cancelling'], $called);
    }

    public function testTerminationCallbacksCanAcceptAtNotation(): void
    {
        $app = new Application;
        $app->terminating(ConcreteTerminator::class . '@terminate');

        $app->terminate();

        $this->assertEquals(1, ConcreteTerminator::$counter);
    }

    public function testBootingCallbacks(): void
    {
        $application = new Application;

        $counter = 0;
        $closure = function ($app) use (&$counter, $application) {
            ++$counter;
            $this->assertSame($application, $app);
        };

        $closure2 = function ($app) use (&$counter, $application) {
            ++$counter;
            $this->assertSame($application, $app);
        };

        $application->booting($closure);
        $application->booting($closure2);

        $application->boot();

        $this->assertEquals(2, $counter);
    }

    public function testBootedCallbacks(): void
    {
        $application = new Application;

        $counter = 0;
        $closure = function ($app) use (&$counter, $application) {
            ++$counter;
            $this->assertSame($application, $app);
        };

        $closure2 = function ($app) use (&$counter, $application) {
            ++$counter;
            $this->assertSame($application, $app);
        };

        $closure3 = function ($app) use (&$counter, $application) {
            ++$counter;
            $this->assertSame($application, $app);
        };

        $application->booting($closure);
        $application->booted($closure);
        $application->booted($closure2);
        $application->booted(static fn (Application $app) => $app->booted($closure3));
        $application->boot();

        $this->assertEquals(4, $counter);

        $application->booted($closure3);

        $this->assertEquals(5, $counter);
    }

    #[TestWith(['bootstrapper'])]
    #[TestWith(['bootstrapper', true], 'HTTP kernel joins an in-progress bootstrap')]
    #[TestWith(['booting'])]
    #[TestWith(['booted'])]
    public function testConcurrentBootWaitsForCallbacksAndBootsOnce(string $phase, bool $throughHttpKernel = false): void
    {
        $app = new Application;
        $entered = new Channel(1);
        $boots = 0;
        $finished = false;
        $pause = static function () use ($entered): void {
            $entered->push(true);
            usleep(5000);
        };
        if ($phase === 'bootstrapper') {
            $app->beforeBootstrapping(BootProviders::class, $pause);
        } else {
            $app->{$phase}($pause);
        }
        $app->booted(static function () use (&$boots): void {
            ++$boots;
        });
        $app->afterBootstrapping(BootProviders::class, static function () use (&$finished): void {
            $finished = true;
        });

        [, $ready] = parallel([
            fn () => $app->bootstrapWith([BootProviders::class]),
            static function () use ($app, $entered, &$finished, $throughHttpKernel): bool {
                self::assertTrue($entered->pop(2));
                if ($throughHttpKernel) {
                    $app->make(HttpKernel::class)->bootstrap();
                } else {
                    $app->boot();
                }
                return $finished;
            },
        ]);

        $this->assertTrue($ready);
        $this->assertSame(1, $boots);
    }

    public function testBootResolvesTheBoundHttpKernelBeforeBootingCallbacks(): void
    {
        $application = new Application;
        $events = [];

        $application->singleton(HttpKernelContract::class, function () use (&$events): HttpKernelContract {
            $events[] = 'kernel';

            return Double::for(HttpKernelContract::class)->strict();
        });
        $application->booting(function () use (&$events): void {
            $events[] = 'booting';
        });

        $application->boot();

        $this->assertSame(['kernel', 'booting'], $events);
    }

    public function testGetNamespace(): void
    {
        foreach (['Hypervel\One\\', 'Hypervel\Two\\'] as $namespace) {
            $app = $this->makeNamespaceApplication(json_encode([
                'autoload' => ['psr-4' => [$namespace => 'app/']],
            ], JSON_THROW_ON_ERROR));

            $this->assertSame($namespace, $app->getNamespace());
        }
    }

    public function testGetNamespaceFromArrayMapping(): void
    {
        $app = $this->makeNamespaceApplication(json_encode([
            'autoload' => ['psr-4' => ['App\\' => ['src/', 'app/']]],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame('App\\', $app->getNamespace());
    }

    public function testGetNamespaceRejectsMissingComposerFile(): void
    {
        $app = $this->makeNamespaceApplication(null);

        $this->expectExceptionObject(new RuntimeException('Unable to detect application namespace.'));

        $app->getNamespace();
    }

    public function testGetNamespaceRejectsUnreadableComposerPath(): void
    {
        $app = $this->makeNamespaceApplication('{}');
        unlink($this->namespaceApplicationPath . '/composer.json');
        mkdir($this->namespaceApplicationPath . '/composer.json');

        $this->expectExceptionObject(new RuntimeException('Unable to detect application namespace.'));

        $app->getNamespace();
    }

    public function testGetNamespaceWrapsMalformedComposerJson(): void
    {
        $app = $this->makeNamespaceApplication('{');

        try {
            $app->getNamespace();

            self::fail('Expected malformed Composer JSON to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to detect application namespace.', $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    public function testGetNamespaceRejectsNonArrayComposerJson(): void
    {
        $app = $this->makeNamespaceApplication('null');

        $this->expectExceptionObject(new RuntimeException('Unable to detect application namespace.'));

        $app->getNamespace();
    }

    public function testGetNamespaceRejectsInvalidPsrFourMap(): void
    {
        $app = $this->makeNamespaceApplication(json_encode([
            'autoload' => ['psr-4' => 'app/'],
        ], JSON_THROW_ON_ERROR));

        $this->expectExceptionObject(new RuntimeException('Unable to detect application namespace.'));

        $app->getNamespace();
    }

    public function testGetNamespaceRejectsInvalidPsrFourPath(): void
    {
        $app = $this->makeNamespaceApplication(json_encode([
            'autoload' => ['psr-4' => ['App\\' => [123]]],
        ], JSON_THROW_ON_ERROR));

        $this->expectExceptionObject(new RuntimeException('Unable to detect application namespace.'));

        $app->getNamespace();
    }

    public function testGetNamespaceDoesNotMatchTwoMissingPaths(): void
    {
        $app = $this->makeNamespaceApplication(json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'missing/']],
        ], JSON_THROW_ON_ERROR), createAppPath: false);

        $this->expectExceptionObject(new RuntimeException('Unable to detect application namespace.'));

        $app->getNamespace();
    }

    // REMOVED: services.php assertions; there is no deferred-provider manifest.

    public function testCachePathsResolveToBootstrapCacheDirectory(): void
    {
        $envKeys = ['APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'];
        $saved = [];

        foreach ($envKeys as $key) {
            if (isset($_SERVER[$key])) {
                $saved[$key] = $_SERVER[$key];
                unset($_SERVER[$key]);
            }
        }

        try {
            $app = new Application('/base/path');

            $ds = DIRECTORY_SEPARATOR;
            $this->assertSame('/base/path' . $ds . 'bootstrap' . $ds . 'cache/config.php', $app->getCachedConfigPath());
            $this->assertSame('/base/path' . $ds . 'bootstrap' . $ds . 'cache/packages.php', $app->getCachedPackagesPath());
            $this->assertSame('/base/path' . $ds . 'bootstrap' . $ds . 'cache/routes-v7.php', $app->getCachedRoutesPath());
            $this->assertSame('/base/path' . $ds . 'bootstrap' . $ds . 'cache/events.php', $app->getCachedEventsPath());
        } finally {
            foreach ($saved as $key => $value) {
                $_SERVER[$key] = $value;
            }
        }
    }

    public function testEnvPathsAreUsedForCachePathsWhenSpecified(): void
    {
        $app = new Application('/base/path');
        $_SERVER['APP_CONFIG_CACHE'] = '/absolute/path/config.php';
        $_SERVER['APP_PACKAGES_CACHE'] = '/absolute/path/packages.php';
        $_SERVER['APP_ROUTES_CACHE'] = '/absolute/path/routes.php';
        $_SERVER['APP_EVENTS_CACHE'] = '/absolute/path/events.php';

        try {
            $this->assertSame('/absolute/path/config.php', $app->getCachedConfigPath());
            $this->assertSame('/absolute/path/packages.php', $app->getCachedPackagesPath());
            $this->assertSame('/absolute/path/routes.php', $app->getCachedRoutesPath());
            $this->assertSame('/absolute/path/events.php', $app->getCachedEventsPath());
        } finally {
            unset(
                $_SERVER['APP_CONFIG_CACHE'],
                $_SERVER['APP_PACKAGES_CACHE'],
                $_SERVER['APP_ROUTES_CACHE'],
                $_SERVER['APP_EVENTS_CACHE'],
            );
        }
    }

    public function testEnvPathsAreUsedAndMadeAbsoluteForCachePathsWhenSpecifiedAsRelative(): void
    {
        $app = new Application('/base/path');
        $_SERVER['APP_CONFIG_CACHE'] = 'relative/path/config.php';
        $_SERVER['APP_PACKAGES_CACHE'] = 'relative/path/packages.php';
        $_SERVER['APP_ROUTES_CACHE'] = 'relative/path/routes.php';
        $_SERVER['APP_EVENTS_CACHE'] = 'relative/path/events.php';

        try {
            $ds = DIRECTORY_SEPARATOR;
            $this->assertSame('/base/path' . $ds . 'relative/path/config.php', $app->getCachedConfigPath());
            $this->assertSame('/base/path' . $ds . 'relative/path/packages.php', $app->getCachedPackagesPath());
            $this->assertSame('/base/path' . $ds . 'relative/path/routes.php', $app->getCachedRoutesPath());
            $this->assertSame('/base/path' . $ds . 'relative/path/events.php', $app->getCachedEventsPath());
        } finally {
            unset(
                $_SERVER['APP_CONFIG_CACHE'],
                $_SERVER['APP_PACKAGES_CACHE'],
                $_SERVER['APP_ROUTES_CACHE'],
                $_SERVER['APP_EVENTS_CACHE'],
            );
        }
    }

    public function testEnvCachePathStartingWithABackslashIsRelativeToTheBasePath(): void
    {
        $app = new Application('/base/path');
        $_SERVER['APP_CONFIG_CACHE'] = '\relative/path/config.php';

        try {
            $this->assertSame('/base/path/\relative/path/config.php', $app->getCachedConfigPath());
        } finally {
            unset($_SERVER['APP_CONFIG_CACHE']);
        }
    }

    public function testEnvPathsAreUsedAndMadeAbsoluteForCachePathsWhenSpecifiedAsRelativeWithEmptyBasePath(): void
    {
        $app = new Application('');
        $_SERVER['APP_CONFIG_CACHE'] = 'relative/path/config.php';
        $_SERVER['APP_PACKAGES_CACHE'] = 'relative/path/packages.php';
        $_SERVER['APP_ROUTES_CACHE'] = 'relative/path/routes.php';
        $_SERVER['APP_EVENTS_CACHE'] = 'relative/path/events.php';

        try {
            $ds = DIRECTORY_SEPARATOR;
            $this->assertSame($ds . 'relative/path/config.php', $app->getCachedConfigPath());
            $this->assertSame($ds . 'relative/path/packages.php', $app->getCachedPackagesPath());
            $this->assertSame($ds . 'relative/path/routes.php', $app->getCachedRoutesPath());
            $this->assertSame($ds . 'relative/path/events.php', $app->getCachedEventsPath());
        } finally {
            unset(
                $_SERVER['APP_CONFIG_CACHE'],
                $_SERVER['APP_PACKAGES_CACHE'],
                $_SERVER['APP_ROUTES_CACHE'],
                $_SERVER['APP_EVENTS_CACHE'],
            );
        }
    }

    public function testEnvPathsAreUsedAndMadeAbsoluteForCachePathsWhenSpecifiedAsRelativeWithNullBasePath(): void
    {
        $app = new Application;
        $_SERVER['APP_CONFIG_CACHE'] = 'relative/path/config.php';
        $_SERVER['APP_PACKAGES_CACHE'] = 'relative/path/packages.php';
        $_SERVER['APP_ROUTES_CACHE'] = 'relative/path/routes.php';
        $_SERVER['APP_EVENTS_CACHE'] = 'relative/path/events.php';

        try {
            $ds = DIRECTORY_SEPARATOR;
            $this->assertSame($ds . 'relative/path/config.php', $app->getCachedConfigPath());
            $this->assertSame($ds . 'relative/path/packages.php', $app->getCachedPackagesPath());
            $this->assertSame($ds . 'relative/path/routes.php', $app->getCachedRoutesPath());
            $this->assertSame($ds . 'relative/path/events.php', $app->getCachedEventsPath());
        } finally {
            unset(
                $_SERVER['APP_CONFIG_CACHE'],
                $_SERVER['APP_PACKAGES_CACHE'],
                $_SERVER['APP_ROUTES_CACHE'],
                $_SERVER['APP_EVENTS_CACHE'],
            );
        }
    }

    public function testEnvPathsAreAbsoluteInWindows(): void
    {
        $app = new Application(__DIR__);
        $app->addAbsoluteCachePathPrefix('C:');
        $_SERVER['APP_CONFIG_CACHE'] = 'C:\framework\config.php';
        $_SERVER['APP_PACKAGES_CACHE'] = 'C:\framework\packages.php';
        $_SERVER['APP_ROUTES_CACHE'] = 'C:\framework\routes.php';
        $_SERVER['APP_EVENTS_CACHE'] = 'C:\framework\events.php';

        try {
            $this->assertSame('C:\framework\config.php', $app->getCachedConfigPath());
            $this->assertSame('C:\framework\packages.php', $app->getCachedPackagesPath());
            $this->assertSame('C:\framework\routes.php', $app->getCachedRoutesPath());
            $this->assertSame('C:\framework\events.php', $app->getCachedEventsPath());
        } finally {
            unset(
                $_SERVER['APP_CONFIG_CACHE'],
                $_SERVER['APP_PACKAGES_CACHE'],
                $_SERVER['APP_ROUTES_CACHE'],
                $_SERVER['APP_EVENTS_CACHE'],
            );
        }
    }

    public function testMacroable(): void
    {
        $app = new Application;
        $app->instance('env', 'foo');

        $app->macro('foo', function (): bool {
            return $this->environment('foo');
        });

        $this->assertTrue($app->foo());

        $app->instance('env', 'bar');

        $this->assertFalse($app->foo());
    }

    public function testUseConfigPath(): void
    {
        $app = new Application;
        $app->useConfigPath(__DIR__ . '/Fixtures/config');
        $app->bootstrapWith([LoadConfiguration::class]);

        $this->assertSame('bar', $app->make('config')->get('app.foo'));
    }

    public function testMergingConfig(): void
    {
        $app = new Application;
        $app->useConfigPath(__DIR__ . '/Fixtures/config');
        $app->bootstrapWith([LoadConfiguration::class]);

        $config = $app->make('config');

        $this->assertSame('UTC', $config->get('app.timezone'));
        $this->assertSame('bar', $config->get('app.foo'));

        $this->assertSame('overwrite', $config->get('broadcasting.default'));
        $this->assertSame('broadcasting', $config->get('broadcasting.custom_option'));
        $this->assertIsArray($config->get('broadcasting.connections.pusher'));
        $this->assertSame(['overwrite' => true], $config->get('broadcasting.connections.reverb'));
        $this->assertSame(['merge' => true], $config->get('broadcasting.connections.new'));

        $this->assertSame('overwrite', $config->get('cache.default'));
        $this->assertSame('cache', $config->get('cache.custom_option'));
        $this->assertIsArray($config->get('cache.stores.database'));
        $this->assertSame(['overwrite' => true], $config->get('cache.stores.array'));
        $this->assertSame(['merge' => true], $config->get('cache.stores.new'));

        $this->assertSame('overwrite', $config->get('database.default'));
        $this->assertSame('database', $config->get('database.custom_option'));
        $this->assertIsArray($config->get('database.connections.pgsql'));
        $this->assertSame(['overwrite' => true], $config->get('database.connections.mysql'));
        $this->assertSame(['merge' => true], $config->get('database.connections.new'));

        $this->assertSame('overwrite', $config->get('filesystems.default'));
        $this->assertSame('filesystems', $config->get('filesystems.custom_option'));
        $this->assertIsArray($config->get('filesystems.disks.s3'));
        $this->assertSame(['overwrite' => true], $config->get('filesystems.disks.local'));
        $this->assertSame(['merge' => true], $config->get('filesystems.disks.new'));

        $this->assertSame('overwrite', $config->get('logging.default'));
        $this->assertSame('logging', $config->get('logging.custom_option'));
        $this->assertIsArray($config->get('logging.channels.single'));
        $this->assertSame(['overwrite' => true], $config->get('logging.channels.stack'));
        $this->assertSame(['merge' => true], $config->get('logging.channels.new'));

        $this->assertSame('overwrite', $config->get('mail.default'));
        $this->assertSame('mail', $config->get('mail.custom_option'));
        $this->assertIsArray($config->get('mail.mailers.ses'));
        $this->assertSame(['overwrite' => true], $config->get('mail.mailers.smtp'));
        $this->assertSame(['merge' => true], $config->get('mail.mailers.new'));

        $this->assertSame('overwrite', $config->get('queue.default'));
        $this->assertSame('queue', $config->get('queue.custom_option'));
        $this->assertIsArray($config->get('queue.connections.redis'));
        $this->assertSame(['overwrite' => true], $config->get('queue.connections.database'));
        $this->assertSame(['merge' => true], $config->get('queue.connections.new'));
        $this->assertSame(['table' => 'custom_batches'], $config->get('queue.batching'));
        $this->assertSame(['driver' => 'file'], $config->get('queue.failed'));

        $this->assertSame('overwrite', $config->get('rate-limiter.default'));
        $this->assertSame('rate-limiter', $config->get('rate-limiter.custom_option'));
        $this->assertIsArray($config->get('rate-limiter.stores.redis'));
        $this->assertSame(['overwrite' => true], $config->get('rate-limiter.stores.database'));
        $this->assertSame(['merge' => true], $config->get('rate-limiter.stores.new'));
    }

    public function testAbortThrowsNotFoundHttpException(): void
    {
        $this->expectExceptionObject(new NotFoundHttpException('Page was not found'));

        $app = new Application;
        $app->abort(404, 'Page was not found');
    }

    public function testAbortThrowsHttpException(): void
    {
        $this->expectExceptionObject(new HttpException(400, 'Request is bad'));

        $app = new Application;
        $app->abort(400, 'Request is bad');
    }

    public function testAbortAcceptsHeaders(): void
    {
        try {
            $app = new Application;
            $app->abort(400, 'Bad request', ['X-FOO' => 'BAR']);
            $this->fail(sprintf('abort must throw an %s.', HttpException::class));
        } catch (HttpException $exception) {
            $this->assertSame(['X-FOO' => 'BAR'], $exception->getHeaders());
        }
    }

    public function testMethodAfterLoadingEnvironmentAddsClosure(): void
    {
        $app = new Application;
        $eventDispatcher = new EventDispatcher($app);
        $app->instance('events', $eventDispatcher);

        $closure = function () {};
        $app->afterLoadingEnvironment($closure);

        $listeners = $app->make('events')->getListeners('bootstrapped: ' . LoadEnvironmentVariables::class);
        $this->assertArrayHasKey(0, $listeners);
    }

    public function testConfigurationIsCachedReturnsFalseWhenNoCacheFile(): void
    {
        $app = $this->makeCacheApplication();

        $this->assertFalse($app->configurationIsCached());
    }

    public function testConfigurationIsCachedReturnsTrueWhenCacheFileExists(): void
    {
        $app = $this->makeCacheApplication();
        file_put_contents($app->getCachedConfigPath(), '<?php return [];');

        $this->assertTrue($app->configurationIsCached());
    }

    public function testConfigurationIsCachedUsesBoundState(): void
    {
        $app = $this->makeCacheApplication();
        $app->instance('config_loaded_from_cache', true);

        $this->assertTrue($app->configurationIsCached());

        file_put_contents($app->getCachedConfigPath(), '<?php return [];');
        $app->instance('config_loaded_from_cache', false);

        $this->assertFalse($app->configurationIsCached());
    }

    public function testConfigurationIsCachedMemoizesFilesystemResult(): void
    {
        $app = $this->makeCacheApplication();
        $cachePath = $app->getCachedConfigPath();

        $this->assertFalse($app->configurationIsCached());

        file_put_contents($cachePath, '<?php return [];');

        $this->assertFalse($app->configurationIsCached());

        $freshApp = new Application($this->cacheApplicationPath);

        $this->assertTrue($freshApp->configurationIsCached());

        unlink($cachePath);

        $this->assertTrue($freshApp->configurationIsCached());
    }

    public function testRoutesAreCached(): void
    {
        $app = $this->makeCacheApplication();
        $app->instance('routes.cached', true);

        $this->assertTrue($app->routesAreCached());

        file_put_contents($app->getCachedRoutesPath(), '<?php return [];');
        $app->instance('routes.cached', false);

        $this->assertFalse($app->routesAreCached());
    }

    public function testRoutesAreNotCachedByInstanceFallsBackToFile(): void
    {
        $app = $this->makeCacheApplication();

        $this->assertFalse($app->routesAreCached());
    }

    public function testRoutesAreCachedReturnsTrueWhenCacheFileExists(): void
    {
        $app = $this->makeCacheApplication();
        file_put_contents($app->getCachedRoutesPath(), '<?php return [];');

        $this->assertTrue($app->routesAreCached());
    }

    public function testRoutesAreCachedMemoizesFilesystemResult(): void
    {
        $app = $this->makeCacheApplication();
        $cachePath = $app->getCachedRoutesPath();

        $this->assertFalse($app->routesAreCached());

        file_put_contents($cachePath, '<?php return [];');

        $this->assertFalse($app->routesAreCached());

        $freshApp = new Application($this->cacheApplicationPath);

        $this->assertTrue($freshApp->routesAreCached());

        unlink($cachePath);

        $this->assertTrue($freshApp->routesAreCached());
    }

    public function testEventsAreCachedReturnsFalseWhenNoCacheFile(): void
    {
        $app = $this->makeCacheApplication();

        $this->assertFalse($app->eventsAreCached());
    }

    public function testEventsAreCachedReturnsTrueWhenCacheFileExists(): void
    {
        $app = $this->makeCacheApplication();
        file_put_contents($app->getCachedEventsPath(), '<?php return [];');

        $this->assertTrue($app->eventsAreCached());
    }

    public function testEventsAreCachedUsesContainerInstance(): void
    {
        $app = $this->makeCacheApplication();
        $app->instance('events.cached', true);

        $this->assertTrue($app->eventsAreCached());
        $this->assertFileDoesNotExist($app->getCachedEventsPath());

        file_put_contents($app->getCachedEventsPath(), '<?php return [];');
        $app->instance('events.cached', false);

        $this->assertFalse($app->eventsAreCached());
    }

    public function testEventsAreCachedChecksFilesystemIfNotSet(): void
    {
        $app = $this->makeCacheApplication();
        $cachePath = $app->getCachedEventsPath();

        $this->assertFalse($app->eventsAreCached());
        $this->assertStringContainsString('events.php', $cachePath);
        $this->assertTrue($app->bound('events.cached'));
        $this->assertFalse($app->make('events.cached'));

        file_put_contents($cachePath, '<?php return [];');

        $this->assertFalse($app->eventsAreCached());

        $freshApp = new Application($this->cacheApplicationPath);

        $this->assertTrue($freshApp->eventsAreCached());

        unlink($cachePath);

        $this->assertTrue($freshApp->eventsAreCached());
    }

    public function testCoreContainerAliasesAreRegisteredByDefault(): void
    {
        $app = new Application;

        $this->assertTrue($app->isAlias(TranslatorContract::class));
        $this->assertSame('translator', $app->getAlias(TranslatorContract::class));
        $this->assertTrue($app->isAlias(PasswordBrokerFactory::class));
        $this->assertSame('auth.password', $app->getAlias(PasswordBrokerFactory::class));
        $this->assertTrue($app->isAlias(PasswordBroker::class));
        $this->assertSame('auth.password.broker', $app->getAlias(PasswordBroker::class));
    }

    public function testAddAbsoluteCachePathPrefixReturnsSelf(): void
    {
        $app = new Application;

        $this->assertSame($app, $app->addAbsoluteCachePathPrefix('s3:'));
    }

    /**
     * Create an application with an isolated cache directory.
     */
    private function makeCacheApplication(): Application
    {
        $this->cacheApplicationPath = ParallelTesting::tempDir('FoundationApplicationCacheTest');

        $files = new Filesystem;
        $files->deleteDirectory($this->cacheApplicationPath);
        $files->makeDirectory($this->cacheApplicationPath . '/bootstrap/cache', 0755, true);

        $app = new Application($this->cacheApplicationPath);

        // Testbench keeps a worker-specific route cache path for the rest of a ParaTest worker.
        $files->ensureDirectoryExists(dirname($app->getCachedRoutesPath()));

        return $app;
    }

    /**
     * Create an application with an isolated Composer namespace mapping.
     */
    private function makeNamespaceApplication(?string $composerContents, bool $createAppPath = true): Application
    {
        $this->namespaceApplicationPath = ParallelTesting::tempDir('FoundationApplicationNamespaceTest');

        $files = new Filesystem;
        $files->deleteDirectory($this->namespaceApplicationPath);
        $files->makeDirectory($this->namespaceApplicationPath, 0755, true);

        if ($createAppPath) {
            $files->makeDirectory($this->namespaceApplicationPath . '/app', 0755, true);
        }

        if ($composerContents !== null) {
            $files->put($this->namespaceApplicationPath . '/composer.json', $composerContents);
        }

        return new Application($this->namespaceApplicationPath);
    }
}

class ApplicationBasicServiceProviderStub extends ServiceProvider
{
    public function boot()
    {
    }

    public function register(): void
    {
    }
}

class ApplicationDisabledServiceProviderStub extends ServiceProvider
{
    public function isEnabled(): bool
    {
        return false;
    }

    public function register(): void
    {
        throw new RuntimeException('register() must not be called on a disabled provider');
    }

    public function boot(): void
    {
        throw new RuntimeException('boot() must not be called on a disabled provider');
    }
}

abstract class AbstractClass
{
}

class ConcreteClass extends AbstractClass
{
}

class NonContractBackedClass
{
}

class ConcreteTerminator
{
    public static int $counter = 0;

    public function terminate(): int
    {
        return self::$counter++;
    }
}

enum ApplicationTestEnvironment: string
{
    case Local = 'local';
    case Staging = 'staging';
}

enum ApplicationTestUnitEnvironment
{
    case staging;
}
