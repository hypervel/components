<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\PHPUnit;

use Carbon\CarbonInterface;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\ConnectionPool\Connection as PoolConnection;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Data\CursorPaginatedDataCollection;
use Hypervel\Data\DataCollection;
use Hypervel\Data\Lazy;
use Hypervel\Data\PaginatedDataCollection;
use Hypervel\Database\Connection;
use Hypervel\Database\Eloquent\Factories\Factory as EloquentFactory;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\SessionConfigurator;
use Hypervel\Encryption\Commands\KeyGenerateCommand;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Testing\DatabaseConnectionResolver;
use Hypervel\Http\Client\Factory as HttpFactory;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Http\Client\Response as HttpClientResponse;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Resources\Json\JsonResource;
use Hypervel\Http\Resources\Json\ResourceCollection;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;
use Hypervel\Http\Response as HttpResponse;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Image;
use Hypervel\NestedSet\NestedSet;
use Hypervel\Process\InvokedProcess;
use Hypervel\Saloon\Http\Connector as SaloonConnector;
use Hypervel\Saloon\Http\PendingRequest as SaloonPendingRequest;
use Hypervel\Saloon\Http\PendingRequest\BootPlugins;
use Hypervel\Saloon\Http\Request as SaloonRequest;
use Hypervel\Support\Carbon;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Redactor;
use Hypervel\Support\Testing\Fakes\NotificationFake;
use Hypervel\Telescope\Watchers\DumpWatcher;
use Hypervel\Testing\ParallelRunner;
use Hypervel\Testing\PHPUnit\AfterEachTestCleanup;
use Hypervel\Testing\PHPUnit\AfterEachTestSubscriber;
use Hypervel\Tests\TestCase;
use Hypervel\Validation\ValidationData;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Laravel\SerializableClosure\SerializableClosure;
use Laravel\SerializableClosure\Serializers\Native;
use Laravel\SerializableClosure\Serializers\Signed;
use Mockery as m;
use Mockery\Exception\InvalidCountException;
use Override;
use PDO;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\SentrySdk;
use Sentry\State\RuntimeContext;
use Sentry\State\RuntimeContextStorageInterface;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Process\Process;
use Symfony\Component\VarDumper\VarDumper;

use function dirname;
use function json_encode;

class AfterEachTestSubscriberTest extends TestCase
{
    use VerifiesDoubles;

    private const string CALLBACK_NAME = self::class;

    #[Override]
    protected function tearDown(): void
    {
        AfterEachTestCleanup::forget(self::CALLBACK_NAME);

        parent::tearDown();
    }

    public function testFrameworkCleanupFlushesEveryMacroableRegistry(): void
    {
        $classes = [
            EloquentFactory::class,
            HttpFactory::class,
            PendingRequest::class,
            HttpClientResponse::class,
            JsonResponse::class,
            RedirectResponse::class,
            Request::class,
            JsonResource::class,
            JsonApiResource::class,
            HttpResponse::class,
            UploadedFile::class,
            Image::class,
            InvokedProcess::class,
            NotificationFake::class,
        ];
        $macro = 'testingStaticStateProbe';

        foreach ($classes as $class) {
            $class::macro($macro, static fn (): string => 'ok');
            $this->assertTrue($class::hasMacro($macro));
        }

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            foreach ($classes as $class) {
                $this->assertFalse($class::hasMacro($macro));
            }
        } finally {
            foreach ($classes as $class) {
                $class::flushMacros();
            }
        }
    }

    public function testFrameworkCleanupDetachesTheFacadeApplication(): void
    {
        $container = new Container;
        $dispatcher = new Dispatcher($container);
        $container->instance('events', $dispatcher);
        Facade::setFacadeApplication($container);

        $this->assertSame($dispatcher, Event::getFacadeRoot());

        $subscriber = new class extends AfterEachTestSubscriber {
            /**
             * Flush framework state for the test.
             */
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertNull(Facade::getFacadeApplication());
            $this->assertNull(Event::getFacadeRoot());
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
        }
    }

    public function testFrameworkCleanupFlushesSharedCarbonStateThroughOneOwner(): void
    {
        $immutable = CarbonImmutable::parse('2026-01-02 03:04:05', 'UTC');
        $mutable = Carbon::instance($immutable);

        CarbonImmutable::macro('carbonCleanupProbe', static fn (): string => 'macro');
        CarbonImmutable::setToStringFormat('Y');
        CarbonImmutable::serializeUsing(static fn (CarbonInterface $date): string => 'serialized');
        CarbonImmutable::setTestNow($immutable);
        CarbonImmutable::useStrictMode(false);

        $this->assertTrue(Carbon::hasMacro('carbonCleanupProbe'));
        $this->assertSame('2026', (string) $mutable);
        $this->assertSame('"serialized"', json_encode($mutable));
        $this->assertSame($immutable->toDateTimeString(), Carbon::now()->toDateTimeString());
        $this->assertFalse(Carbon::isStrictModeEnabled());
        $this->assertFalse(CarbonImmutable::isStrictModeEnabled());

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        $subscriber->flushFrameworkStateForTest();

        $immutable = CarbonImmutable::parse('2026-01-02 03:04:05', 'UTC');
        $mutable = Carbon::instance($immutable);

        $this->assertFalse(Carbon::hasMacro('carbonCleanupProbe'));
        $this->assertFalse(CarbonImmutable::hasMacro('carbonCleanupProbe'));
        $this->assertSame('2026-01-02 03:04:05', (string) $immutable);
        $this->assertSame('2026-01-02 03:04:05', (string) $mutable);
        $this->assertSame('"2026-01-02T03:04:05.000000Z"', json_encode($immutable));
        $this->assertSame('"2026-01-02T03:04:05.000000Z"', json_encode($mutable));
        $this->assertFalse(Carbon::hasTestNow());
        $this->assertFalse(CarbonImmutable::hasTestNow());
        $this->assertTrue(Carbon::isStrictModeEnabled());
        $this->assertTrue(CarbonImmutable::isStrictModeEnabled());
    }

    public function testFrameworkCleanupFlushesInheritedRequestStaticState(): void
    {
        $request = new Request;
        $request->setFormat('testing', 'application/x-testing');
        Request::enableHttpMethodParameterOverride();
        Request::setAllowedHttpMethodOverride(['PATCH']);
        Request::setFactory(static fn (): Request => new Request(attributes: ['from_factory' => true]));
        Request::setDefaultUserResolver(static fn (): string => 'user');

        $this->assertSame(['application/x-testing'], Request::getMimeTypes('testing'));
        $this->assertTrue(Request::getHttpMethodParameterOverride());
        $this->assertSame(['PATCH'], Request::getAllowedHttpMethodOverride());
        $this->assertTrue(Request::create('/')->attributes->get('from_factory'));
        $this->assertSame('user', $request->user());

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertSame([], Request::getMimeTypes('testing'));
            $this->assertFalse(Request::getHttpMethodParameterOverride());
            $this->assertNull(Request::getAllowedHttpMethodOverride());
            $this->assertNull(Request::create('/')->attributes->get('from_factory'));
            $this->assertNull($request->user());
        } finally {
            Request::flushState();
        }
    }

    public function testFrameworkCleanupClearsCheckedResourceCollections(): void
    {
        new ResourceCollection([]);
        $collections = new ReflectionProperty(ResourceCollection::class, 'checkedResourceCollections');
        $this->assertArrayHasKey(ResourceCollection::class, $collections->getValue());

        (new AfterEachTestSubscriber)->flushStateAfterTest();

        $this->assertSame([], $collections->getValue());
    }

    public function testFrameworkCleanupFlushesValidationDataPlaceholderState(): void
    {
        ValidationData::encodeAttribute('profile\.name');
        $placeholderHash = new ReflectionProperty(ValidationData::class, 'placeholderHash');

        $this->assertIsString($placeholderHash->getValue());

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertNull($placeholderHash->getValue());
        } finally {
            ValidationData::flushState();
        }
    }

    public function testFrameworkCleanupFlushesParallelRunnerResolvers(): void
    {
        $applicationResolver = static fn () => null;
        $runnerResolver = static fn () => null;

        ParallelRunner::resolveApplicationUsing($applicationResolver);
        ParallelRunner::resolveRunnerUsing($runnerResolver);

        $applicationResolverProperty = new ReflectionProperty(ParallelRunner::class, 'applicationResolver');
        $runnerResolverProperty = new ReflectionProperty(ParallelRunner::class, 'runnerResolver');

        $this->assertSame($applicationResolver, $applicationResolverProperty->getValue());
        $this->assertSame($runnerResolver, $runnerResolverProperty->getValue());

        (new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        })->flushFrameworkStateForTest();

        $this->assertNull($applicationResolverProperty->getValue());
        $this->assertNull($runnerResolverProperty->getValue());
    }

    public function testFrameworkCleanupFlushesSerializableClosureGlobals(): void
    {
        SerializableClosure::setSecretKey('secret');
        SerializableClosure::transformUseVariablesUsing(static fn (array $variables): array => $variables);
        SerializableClosure::resolveUseVariablesUsing(static fn (array $variables): array => $variables);

        $this->assertNotNull(Signed::$signer);
        $this->assertNotNull(Native::$transformUseVariables);
        $this->assertNotNull(Native::$resolveUseVariables);

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertNull(Signed::$signer);
            $this->assertNull(Native::$transformUseVariables);
            $this->assertNull(Native::$resolveUseVariables);
        } finally {
            SerializableClosure::setSecretKey(null);
            SerializableClosure::transformUseVariablesUsing(null);
            SerializableClosure::resolveUseVariablesUsing(null);
        }
    }

    public function testFrameworkCleanupFlushesKeyGenerateCommandProhibition(): void
    {
        KeyGenerateCommand::prohibit();
        $prohibited = new ReflectionProperty(KeyGenerateCommand::class, 'prohibitedFromRunning');

        $this->assertTrue($prohibited->getValue());

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertFalse($prohibited->getValue());
        } finally {
            KeyGenerateCommand::flushState();
        }
    }

    public function testFrameworkCleanupFlushesNestedSetMetadata(): void
    {
        $classes = new ReflectionProperty(NestedSet::class, 'nodeClasses');
        $classes->setValue(null, [self::class => false]);

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertSame([], $classes->getValue());
        } finally {
            NestedSet::flushState();
        }
    }

    public function testFrameworkCleanupFlushesNeutralAndPdoConnectionState(): void
    {
        $macro = 'databaseCleanupProbe';
        Connection::macro($macro, static fn (): string => 'macro');
        Connection::resolverFor('cleanup', static fn (): null => null);
        PdoConnection::configureSessionUsing(new class implements SessionConfigurator {
            public function state(PdoConnection $connection): ?string
            {
                return 'state';
            }

            public function apply(PDO $pdo, string $state, PdoConnection $connection): void
            {
            }
        });

        $connection = new PdoConnection(
            new PDO('sqlite::memory:'),
            ':memory:',
            '',
            ['driver' => 'sqlite', 'name' => 'cleanup']
        );
        $connection->getPdo();

        $sessionConfigurators = new ReflectionProperty(PdoConnection::class, 'sessionConfigurators');
        $physicalSessionStates = new ReflectionProperty(PdoConnection::class, 'physicalSessionStates');

        $this->assertTrue(Connection::hasMacro($macro));
        $this->assertNotNull(Connection::getResolver('cleanup'));
        $this->assertCount(1, $sessionConfigurators->getValue());
        $this->assertCount(1, $physicalSessionStates->getValue());

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushFrameworkStateForTest(): void
            {
                $this->flushFrameworkState();
            }
        };

        try {
            $subscriber->flushFrameworkStateForTest();

            $this->assertFalse(Connection::hasMacro($macro));
            $this->assertNull(Connection::getResolver('cleanup'));
            $this->assertSame([], $sessionConfigurators->getValue());
            $this->assertNull($physicalSessionStates->getValue());
        } finally {
            PdoConnection::flushState();
        }
    }

    public function testDataCleanupFlushesEveryMacroableRegistry(): void
    {
        $classes = [
            CursorPaginatedDataCollection::class,
            DataCollection::class,
            Lazy::class,
            PaginatedDataCollection::class,
        ];
        $macro = 'dataCleanupProbe';

        foreach ($classes as $class) {
            $class::macro($macro, static fn (): string => 'macro');
            $this->assertTrue($class::hasMacro($macro));
        }

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushDataStateForTest(): void
            {
                $this->flushDataState();
            }
        };

        try {
            $subscriber->flushDataStateForTest();

            foreach ($classes as $class) {
                $this->assertFalse($class::hasMacro($macro));
            }
        } finally {
            foreach ($classes as $class) {
                $class::flushMacros();
            }
        }
    }

    public function testFrameworkCleanupFlushesSaloonStaticState(): void
    {
        $macro = 'saloonCleanupProbe';
        SaloonConnector::macro($macro, static fn (): string => 'connector');
        SaloonPendingRequest::macro($macro, static fn (): string => 'pending');
        SaloonRequest::macro($macro, static fn (): string => 'request');
        $methods = new ReflectionProperty(BootPlugins::class, 'methods');
        $methods->setValue(null, [self::class => ['bootTesting']]);

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushSaloonStateForTest(): void
            {
                $this->flushSaloonState();
            }
        };

        try {
            $subscriber->flushSaloonStateForTest();

            $this->assertFalse(SaloonConnector::hasMacro($macro));
            $this->assertFalse(SaloonPendingRequest::hasMacro($macro));
            $this->assertFalse(SaloonRequest::hasMacro($macro));
            $this->assertSame([], $methods->getValue());
        } finally {
            SaloonConnector::flushState();
            SaloonPendingRequest::flushState();
            BootPlugins::flushState();
            SaloonRequest::flushState();
        }
    }

    public function testFrameworkCleanupFlushesSentrySdkState(): void
    {
        $storage = new class implements RuntimeContextStorageInterface {
            public ?RuntimeContext $runtimeContext = null;

            /**
             * Return the stored runtime context.
             */
            public function get(): ?RuntimeContext
            {
                return $this->runtimeContext;
            }

            /**
             * Store a runtime context.
             */
            public function set(RuntimeContext $runtimeContext): void
            {
                $this->runtimeContext = $runtimeContext;
            }

            /**
             * Remove the stored runtime context.
             */
            public function remove(): ?RuntimeContext
            {
                $runtimeContext = $this->runtimeContext;
                $this->runtimeContext = null;

                return $runtimeContext;
            }
        };
        SentrySdk::init();
        SentrySdk::setCancellationDetector(Coroutine::causedByCancellation(...));
        SentrySdk::setRuntimeContextStorage($storage);
        SentrySdk::startContext();
        $previousHub = SentrySdk::getCurrentHub();
        $cancellation = new CanceledException('Canceled.');
        $client = ClientBuilder::create([
            'default_integrations' => false,
            'before_send' => static fn (): never => throw $cancellation,
        ])->getClient();

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushSentryStateForTest(): void
            {
                $this->flushSentryState();
            }
        };

        $this->assertNotNull($storage->get());
        $caught = null;

        try {
            $client->captureMessage('before flush');
        } catch (CanceledException $exception) {
            $caught = $exception;
        }

        $this->assertSame($cancellation, $caught);

        $subscriber->flushSentryStateForTest();

        $this->assertNull($storage->get());
        $this->assertNotSame($previousHub, SentrySdk::getCurrentHub());
        $this->assertNull($client->captureMessage('after flush'));

        SentrySdk::startContext();

        $this->assertNull($storage->get());

        SentrySdk::endContext();
    }

    public function testStandaloneTestingSkipsSentrySdkCleanupWhenHypervelSentryIsAbsent(): void
    {
        $subscriberPath = dirname(__DIR__, 3) . '/src/testing/src/PHPUnit/AfterEachTestSubscriber.php';
        $script = <<<'PHP'
namespace PHPUnit\Event\Test {
    interface Finished {}
    interface FinishedSubscriber {
        public function notify(Finished $event): void;
    }
}

namespace Sentry {
    final class SentrySdk {}
}

namespace {
    require $GLOBALS['argv'][1];

    $subscriber = new class extends \Hypervel\Testing\PHPUnit\AfterEachTestSubscriber {
        public function flushSentryStateForTest(): void
        {
            $this->flushSentryState();
        }
    };

    $subscriber->flushSentryStateForTest();
    echo 'ok';
}
PHP;

        $process = new Process(
            command: [PHP_BINARY, '-r', $script, '--', $subscriberPath],
            timeout: 15,
        );
        $process->run();

        $this->assertSame('ok', $process->getOutput(), $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    public function testTelescopeCleanupReleasesTheDumpHandler(): void
    {
        DumpWatcher::flushState();
        VarDumper::setHandler(static function (): void {
        });
        (new DumpWatcher(new Redactor, Double::for(CacheFactory::class)->strict(), ['always' => true]))
            ->register(Double::for(ApplicationContract::class, override: true)->strict()->instance());

        $handler = new ReflectionProperty(VarDumper::class, 'handler');
        $this->assertNotNull($handler->getValue());

        $subscriber = new class extends AfterEachTestSubscriber {
            public function flushTelescopeStateForTest(): void
            {
                $this->flushTelescopeState();
            }
        };

        $subscriber->flushTelescopeStateForTest();

        $this->assertNull($handler->getValue());
    }

    public function testFlushStateAfterTestRunsCustomCallbacksBeforeFrameworkCleanup(): void
    {
        $subscriber = new class extends AfterEachTestSubscriber {
            /**
             * The observed cleanup order.
             *
             * @var array<int, string>
             */
            public array $order = [];

            /**
             * Flush framework-owned static state.
             */
            protected function flushFrameworkState(): void
            {
                $this->order[] = 'framework';
            }
        };

        AfterEachTestCleanup::flushUsing(self::CALLBACK_NAME, function () use ($subscriber): void {
            $subscriber->order[] = 'custom';
        });

        $subscriber->flushStateAfterTest();

        $this->assertSame(['custom', 'framework'], $subscriber->order);
    }

    public function testFlushStateAfterTestRunsFrameworkCleanupWhenCustomCallbackThrows(): void
    {
        $subscriber = new class extends AfterEachTestSubscriber {
            /**
             * The observed cleanup order.
             *
             * @var array<int, string>
             */
            public array $order = [];

            /**
             * Flush framework-owned static state.
             */
            protected function flushFrameworkState(): void
            {
                $this->order[] = 'framework';
            }
        };
        $expectedException = new RuntimeException('custom cleanup failed');

        AfterEachTestCleanup::flushUsing(self::CALLBACK_NAME, function () use ($subscriber, $expectedException): void {
            $subscriber->order[] = 'custom';

            throw $expectedException;
        });

        try {
            $subscriber->flushStateAfterTest();

            $this->fail('Expected cleanup exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }

        $this->assertSame(['custom', 'framework'], $subscriber->order);
    }

    public function testFlushStateAfterTestRunsFrameworkCleanupWhenMockeryVerificationFails(): void
    {
        $subscriber = new class extends AfterEachTestSubscriber {
            public bool $frameworkStateFlushed = false;

            /**
             * Flush framework-owned static state.
             */
            protected function flushFrameworkState(): void
            {
                $this->frameworkStateFlushed = true;
            }
        };
        m::mock()->shouldReceive('expected')->once();

        try {
            $subscriber->flushStateAfterTest();
            $this->fail('Expected Mockery verification to fail.');
        } catch (InvalidCountException) {
            $this->addToAssertionCount(1);
        }

        $this->assertTrue($subscriber->frameworkStateFlushed);
    }

    public function testCustomCleanupFailureRemainsPrimaryWhenMockeryAlsoFails(): void
    {
        $subscriber = new class extends AfterEachTestSubscriber {
            public bool $frameworkStateFlushed = false;

            /**
             * Flush framework-owned static state.
             */
            protected function flushFrameworkState(): void
            {
                $this->frameworkStateFlushed = true;
            }
        };
        $expectedException = new RuntimeException('custom cleanup failed');
        AfterEachTestCleanup::flushUsing(self::CALLBACK_NAME, static function () use ($expectedException): never {
            throw $expectedException;
        });
        m::mock()->shouldReceive('expected')->once();

        try {
            $subscriber->flushStateAfterTest();
            $this->fail('Expected cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }

        $this->assertTrue($subscriber->frameworkStateFlushed);
    }

    public function testEarlierCleanupFailureRemainsPrimaryWhenFrameworkCleanupAlsoFails(): void
    {
        $frameworkFailure = new RuntimeException('framework cleanup failed');
        $subscriber = new class($frameworkFailure) extends AfterEachTestSubscriber {
            public bool $frameworkStateFlushed = false;

            public function __construct(private RuntimeException $failure)
            {
            }

            /**
             * Flush framework-owned static state.
             */
            protected function flushFrameworkState(): void
            {
                $this->frameworkStateFlushed = true;

                throw $this->failure;
            }
        };
        $expectedException = new RuntimeException('custom cleanup failed');
        AfterEachTestCleanup::flushUsing(self::CALLBACK_NAME, static function () use ($expectedException): never {
            throw $expectedException;
        });

        try {
            $subscriber->flushStateAfterTest();
            $this->fail('Expected cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }

        $this->assertTrue($subscriber->frameworkStateFlushed);
    }

    public function testDatabaseCleanupFailureDoesNotSkipFrameworkStateReset(): void
    {
        $expectedException = new RuntimeException('database cleanup failed');
        $connection = new class($expectedException) implements PoolConnection {
            public function __construct(private RuntimeException $exception)
            {
            }

            public function getConnection(): mixed
            {
                return null;
            }

            public function reconnect(): bool
            {
                return true;
            }

            public function check(): bool
            {
                return true;
            }

            public function close(): bool
            {
                return true;
            }

            public function release(): void
            {
            }

            public function discard(): void
            {
                throw $this->exception;
            }
        };
        $property = (new ReflectionClass(DatabaseConnectionResolver::class))
            ->getProperty('pooledConnections');
        $property->setValue(null, ['testing' => $connection]);
        $subscriber = new class extends AfterEachTestSubscriber {
            public bool $frameworkStateFlushed = false;

            protected function flushFrameworkState(): void
            {
                $this->frameworkStateFlushed = true;
            }
        };

        try {
            $subscriber->flushStateAfterTest();
            $this->fail('Expected database cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }

        $this->assertTrue($subscriber->frameworkStateFlushed);
    }

    public function testFirstPreparationTracksCleanupWithoutFlushing(): void
    {
        $subscriber = new AfterEachTestSubscriberStateStub;

        $subscriber->handlePreparationStarted();

        $this->assertTrue($subscriber->cleanupIsPending());
        $this->assertSame(0, $subscriber->cleanupCount);
    }

    public function testPreparedTestCleansOnceWithoutExecutionFinishedRetry(): void
    {
        $subscriber = new AfterEachTestSubscriberStateStub;

        $subscriber->handlePreparationStarted();
        $subscriber->finishTest();
        $subscriber->handleExecutionFinished();

        $this->assertFalse($subscriber->cleanupIsPending());
        $this->assertSame(1, $subscriber->cleanupCount);
    }

    public function testNextPreparationCleansUnpreparedTestAndTracksCurrentTest(): void
    {
        $subscriber = new AfterEachTestSubscriberStateStub;

        $subscriber->handlePreparationStarted();
        $subscriber->handlePreparationStarted();

        $this->assertTrue($subscriber->cleanupIsPending());
        $this->assertSame(1, $subscriber->cleanupCount);

        $subscriber->finishTest();

        $this->assertFalse($subscriber->cleanupIsPending());
        $this->assertSame(2, $subscriber->cleanupCount);
    }

    public function testExecutionFinishedCleansLastUnpreparedTest(): void
    {
        $subscriber = new AfterEachTestSubscriberStateStub;

        $subscriber->handlePreparationStarted();
        $subscriber->handleExecutionFinished();

        $this->assertFalse($subscriber->cleanupIsPending());
        $this->assertSame(1, $subscriber->cleanupCount);
    }

    public function testThrowingDeferredCleanupIsNotRetriedAndCurrentTestRemainsTracked(): void
    {
        $subscriber = new AfterEachTestSubscriberStateStub;
        $expectedException = new RuntimeException('cleanup failed');

        $subscriber->handlePreparationStarted();
        $subscriber->cleanupFailure = $expectedException;

        try {
            $subscriber->handlePreparationStarted();
            $this->fail('Expected deferred cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }

        $this->assertTrue($subscriber->cleanupIsPending());
        $this->assertSame(1, $subscriber->cleanupCount);

        $subscriber->cleanupFailure = null;
        $subscriber->finishTest();
        $subscriber->handleExecutionFinished();

        $this->assertFalse($subscriber->cleanupIsPending());
        $this->assertSame(2, $subscriber->cleanupCount);
    }

    public function testThrowingFinishedCleanupIsNotRetried(): void
    {
        $subscriber = new AfterEachTestSubscriberStateStub;
        $expectedException = new RuntimeException('cleanup failed');

        $subscriber->handlePreparationStarted();
        $subscriber->cleanupFailure = $expectedException;

        try {
            $subscriber->finishTest();
            $this->fail('Expected finished cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($expectedException, $exception);
        }

        $subscriber->cleanupFailure = null;
        $subscriber->handleExecutionFinished();

        $this->assertFalse($subscriber->cleanupIsPending());
        $this->assertSame(1, $subscriber->cleanupCount);
    }
}

class AfterEachTestSubscriberStateStub extends AfterEachTestSubscriber
{
    public int $cleanupCount = 0;

    public ?RuntimeException $cleanupFailure = null;

    /**
     * Flush test state or throw the configured failure.
     */
    #[Override]
    public function flushStateAfterTest(): void
    {
        ++$this->cleanupCount;

        if ($this->cleanupFailure !== null) {
            throw $this->cleanupFailure;
        }
    }

    /**
     * Finish a prepared test through the pending-cleanup path.
     */
    public function finishTest(): void
    {
        $this->flushPendingCleanup();
    }

    /**
     * Determine whether cleanup remains pending.
     */
    public function cleanupIsPending(): bool
    {
        return $this->cleanupPending;
    }
}
