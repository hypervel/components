<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Http\Kernel;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Http\Request;
use Hypervel\Sentry\Facade;
use Hypervel\Sentry\Features\Feature;
use Hypervel\Sentry\Http\FlushEventsMiddleware;
use Hypervel\Sentry\Http\SetRequestIpMiddleware;
use Hypervel\Sentry\Hub;
use Hypervel\Sentry\SentryConfig;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Sentry\Tracing\BacktraceHelper;
use Hypervel\Sentry\Tracing\Middleware as TracingMiddleware;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Di\Fixtures\ProxySources;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\Hub as SdkHub;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function dirname;
use function realpath;
use function str_contains;
use function symlink;

class ServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    private ?string $proxyFile = null;

    protected array $setupConfig = [
        'sentry.error_types' => E_ALL ^ E_DEPRECATED ^ E_USER_DEPRECATED,
    ];

    /**
     * Remove the temporary proxy file from the Testbench application.
     */
    protected function tearDown(): void
    {
        try {
            if ($this->proxyFile !== null) {
                (new Filesystem)->delete($this->proxyFile);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testIsBound(): void
    {
        $this->assertTrue(app()->bound('sentry'));
        $this->assertSame(app('sentry'), Facade::getFacadeRoot());
        $this->assertInstanceOf(HubInterface::class, app('sentry'));
    }

    public function testRegisteringASecondProviderFails(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs(
            'Sentry provider [' . ConflictingSentryServiceProvider::class . '] cannot be registered because another Sentry provider is already registered. Add [hypervel/sentry] to [extra.hypervel.dont-discover] before registering a custom provider, or remove the custom provider.'
        );

        $this->app->register(ConflictingSentryServiceProvider::class);
    }

    #[Depends('testIsBound')]
    public function testEnvironment(): void
    {
        $this->assertEquals('testing', app('sentry')->getClient()->getOptions()->getEnvironment());
    }

    #[Depends('testIsBound')]
    public function testDsnWasSetFromConfig(): void
    {
        $options = app('sentry')->getClient()->getOptions();

        $this->assertEquals('https://sentry.dev', $options->getDsn()->getScheme() . '://' . $options->getDsn()->getHost());
        $this->assertEquals(123, $options->getDsn()->getProjectId());
        $this->assertEquals('publickey', $options->getDsn()->getPublicKey());
    }

    #[TestWith(['bad://private@invalid.example/1'])]
    #[TestWith(['0'])]
    public function testInvalidConfiguredDsnStopsBootInsteadOfUsingTheSdkDefault(string $dsn): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Invalid [sentry.dsn]. Correct or remove the DSN in your configuration or environment (SENTRY_HYPERVEL_DSN or SENTRY_DSN).');

        $this->withEnvironmentValue('SENTRY_DSN', null, function () use ($dsn): void {
            $_SERVER['SENTRY_DSN'] = 'https://public@fallback.invalid/1';
            $this->resetApplicationWithConfig(['sentry.dsn' => $dsn]);
        });
    }

    public function testScopeConfiguredBeforeClientResolutionIsPreserved(): void
    {
        SentrySdk::init();
        SentrySdk::getCurrentHub()->configureScope(static function (Scope $scope): void {
            $scope->setTag('configured_before_client', 'preserved');
        });
        $this->app->forgetInstance(HubInterface::class);
        CoroutineContext::forget(Hub::CONTEXT_STACK_KEY);

        $event = Event::createEvent();
        $this->getSentryHubFromContainer()->configureScope(
            static function (Scope $scope) use (&$event): void {
                $event = $scope->applyToEvent($event);
            },
        );

        $this->assertSame('preserved', $event->getTags()['configured_before_client'] ?? null);
    }

    #[Depends('testIsBound')]
    public function testErrorTypesWasSetFromConfig(): void
    {
        $this->assertEquals(
            E_ALL ^ E_DEPRECATED ^ E_USER_DEPRECATED,
            app('sentry')->getClient()->getOptions()->getErrorTypes()
        );
    }

    public function testConsoleProcessesKeepTheConfiguredConnectionSharing(): void
    {
        $this->assertTrue($this->getSentryClientFromContainer()->getOptions()->isShareHandleEnabled());
    }

    #[Depends('testIsBound')]
    public function testArtisanCommandsAreRegistered(): void
    {
        $this->assertArrayHasKey('sentry:test', Artisan::all());
        $this->assertArrayHasKey('sentry:publish', Artisan::all());
    }

    public function testRootTelemetryFlushesAtApplicationTermination(): void
    {
        $client = Double::for(ClientInterface::class)->strict();
        $client->expects('flush')
            ->with(Argument::none())
            ->returns(new Result(ResultStatus::success()));
        $previousHub = SentrySdk::getCurrentHub();

        try {
            SentrySdk::setCurrentHub(new SdkHub($client));

            $this->app->terminate();
        } finally {
            SentrySdk::setCurrentHub($previousHub);
        }
    }

    public function testApplicationTerminationDoesNotFlushAnActiveExecutionContext(): void
    {
        $flushed = false;
        $client = Double::for(ClientInterface::class)->strict();
        $client->expects('getOptions')
            ->returns(new Options);
        $client->expects('flush')
            ->with(null)
            ->resolves(static function () use (&$flushed): Result {
                $flushed = true;

                return new Result(ResultStatus::success());
            });
        $previousHub = SentrySdk::getCurrentHub();
        $hub = new SdkHub($client);

        try {
            SentrySdk::setCurrentHub($hub);
            SentrySdk::startContext($hub);

            $this->app->terminate();

            $this->assertFalse($flushed);

            SentrySdk::endContext();

            $this->assertTrue($flushed);
        } finally {
            SentrySdk::endContext();
            SentrySdk::setCurrentHub($previousHub);
        }
    }

    public function testMiddlewareRegistersThroughTheKernelContract(): void
    {
        $kernel = Double::for(Kernel::class)->strict();
        $kernel->expects('prependMiddleware')
            ->with(TracingMiddleware::class)
            ->ordered();
        $kernel->expects('prependMiddleware')
            ->with(FlushEventsMiddleware::class)
            ->ordered();
        $kernel->expects('pushMiddleware')->never();
        $this->app->instance(Kernel::class, $kernel);

        (new InspectableSentryServiceProvider($this->app))
            ->registerMiddlewareForTest();
    }

    #[DataProvider('userInfoCollectionProvider')]
    public function testRequestIpMiddlewareIsRegisteredOnlyWhenUserInfoIsCollected(array $config, bool $registered): void
    {
        $this->resetApplicationWithConfig($config);
        $kernel = Double::for(Kernel::class)->strict();
        $kernel->expects('prependMiddleware')
            ->with(TracingMiddleware::class)
            ->ordered();
        $kernel->expects('prependMiddleware')
            ->with(FlushEventsMiddleware::class)
            ->ordered();

        if ($registered) {
            $kernel->expects('pushMiddleware')
                ->with(SetRequestIpMiddleware::class)
                ->ordered();
        } else {
            $kernel->expects('pushMiddleware')->never();
        }

        $this->app->instance(Kernel::class, $kernel);

        (new InspectableSentryServiceProvider($this->app))
            ->registerMiddlewareForTest();
    }

    /**
     * Provide user info collection settings and whether the request IP middleware is registered.
     *
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function userInfoCollectionProvider(): array
    {
        return [
            'send default pii' => [['sentry.send_default_pii' => true], true],
            'data collection defaults' => [['sentry.send_default_pii' => false, 'sentry.data_collection' => []], true],
            'user info disabled' => [['sentry.send_default_pii' => true, 'sentry.data_collection' => ['user_info' => false]], false],
        ];
    }

    public function testLegacyAndZeroRateTracingOptionsKeepFeatureSpansEnabled(): void
    {
        config()->set('sentry.enable_tracing', true);
        config()->set('sentry.traces_sample_rate', null);
        config()->set('sentry.traces_sampler', null);

        $this->assertTrue((new InspectableSentryFeature($this->app))->canRecordSpansForTest());

        config()->set('sentry.enable_tracing', null);
        config()->set('sentry.traces_sample_rate', 0.0);

        $this->assertTrue((new InspectableSentryFeature($this->app))->canRecordSpansForTest());
    }

    public function testFeatureCapabilitiesRequireAnActiveEndpointAndUsableBreadcrumbLimit(): void
    {
        config()->set('sentry.dsn', null);
        config()->set('sentry.spotlight', false);
        config()->set('sentry.traces_sample_rate', 1.0);

        $inactive = new InspectableSentryFeature($this->app);
        $this->assertFalse($inactive->canRecordSpansForTest());
        $this->assertFalse($inactive->canRecordBreadcrumbsForTest());

        config()->set('sentry.dsn', '(FALSE)');
        config()->set('sentry.spotlight', '0');

        $this->assertFalse((new InspectableSentryFeature($this->app))->canRecordSpansForTest());

        config()->set('sentry.spotlight', 'http://localhost:8969/stream');
        config()->set('sentry.max_breadcrumbs', 0);

        $active = new InspectableSentryFeature($this->app);
        $this->assertTrue($active->canRecordSpansForTest());
        $this->assertFalse($active->canRecordBreadcrumbsForTest());
    }

    public function testPartialFeatureRecordsUseSharedOptionalDefaults(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs' => [
                'logs' => false,
                'custom' => true,
            ],
            'sentry.tracing' => [
                'sql_queries' => false,
                'custom' => true,
            ],
        ]);

        $config = (new InspectableSentryServiceProvider($this->app))->userConfigForTest();

        $this->assertSame($this->app->make(SentryConfig::class)->all(), $config);
        $this->assertFalse($config['breadcrumbs']['logs']);
        $this->assertTrue($config['breadcrumbs']['cache']);
        $this->assertTrue($config['breadcrumbs']['custom']);
        $this->assertFalse($config['tracing']['sql_queries']);
        $this->assertSame(100, $config['tracing']['sql_origin_threshold_ms']);
        $this->assertTrue($config['tracing']['custom']);
    }

    public function testSpotlightUrlInstrumentsGuzzleRequests(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.dsn' => null,
            'sentry.spotlight' => 'http://localhost:8969/stream',
            'sentry_test.override_dsn' => true,
        ]);

        $handler = new MockHandler([new PsrResponse]);
        (new Client(['handler' => $handler]))->get('https://example.com');

        $this->assertTrue($handler->getLastRequest()->hasHeader('sentry-trace'));
    }

    public function testGeneratedProxiesOfExcludedSourcesAreNotInApp(): void
    {
        $repositoryPath = dirname(__DIR__, 2);
        $proxyFile = $this->createProxyFile();
        $sourceFile = (new ReflectionClass(SentryServiceProvider::class))->getFileName();

        ProxySources::with([$proxyFile => $sourceFile], function () use ($repositoryPath, $proxyFile): void {
            $this->resetApplicationWithConfig([
                'sentry.in_app_exclude' => [$repositoryPath . '/src', $repositoryPath . '/vendor'],
            ]);

            $this->assertSame(__FILE__, $this->firstInAppFrameFileAfterProxyFrame($proxyFile));
        });
    }

    public function testGeneratedProxiesAreClassifiedAgainstSymlinkedExclusions(): void
    {
        $directory = ParallelTesting::tempDir('SentryServiceProviderTest');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($directory);
        $filesystem->ensureDirectoryExists($directory);
        $repositoryLink = $directory . '/repository';
        symlink(dirname(__DIR__, 2), $repositoryLink);
        $proxyFile = $this->createProxyFile();
        $sourceFile = (new ReflectionClass(SentryServiceProvider::class))->getFileName();

        try {
            ProxySources::with([$proxyFile => $sourceFile], function () use ($repositoryLink, $proxyFile): void {
                $this->resetApplicationWithConfig([
                    'sentry.in_app_exclude' => [$repositoryLink . '/src', $repositoryLink . '/vendor'],
                ]);

                $this->assertSame(__FILE__, $this->firstInAppFrameFileAfterProxyFrame($proxyFile));
            });
        } finally {
            unlink($repositoryLink);
            $filesystem->deleteDirectory($directory);
        }
    }

    public function testInAppIncludeCoveringGeneratedProxiesKeepsThemInApp(): void
    {
        $repositoryPath = dirname(__DIR__, 2);
        $proxyFile = $this->createProxyFile();
        $sourceFile = (new ReflectionClass(SentryServiceProvider::class))->getFileName();

        ProxySources::with([$proxyFile => $sourceFile], function () use ($repositoryPath, $proxyFile): void {
            $this->resetApplicationWithConfig([
                'sentry.in_app_exclude' => [$repositoryPath . '/src', $repositoryPath . '/vendor'],
                'sentry.in_app_include' => [dirname($proxyFile)],
            ]);

            $this->assertSame($proxyFile, $this->firstInAppFrameFileAfterProxyFrame($proxyFile));
        });
    }

    public function testGeneratedProxiesOfIncludedSourcesStayInAppUnderABroadExclusion(): void
    {
        $proxyFile = $this->createProxyFile();
        $sourceFile = (new ReflectionClass(SentryServiceProvider::class))->getFileName();

        ProxySources::with([$proxyFile => $sourceFile], function () use ($proxyFile, $sourceFile): void {
            $this->resetApplicationWithConfig([
                'sentry.in_app_exclude' => [base_path()],
                'sentry.in_app_include' => [dirname($sourceFile)],
            ]);

            $this->assertSame($proxyFile, $this->firstInAppFrameFileAfterProxyFrame($proxyFile));
        });
    }

    public function testFeatureFailureIsLoggedWithoutOverwritingItsInstanceOrSkippingBoot(): void
    {
        $exception = new RuntimeException('Feature registration failed.');
        $feature = new FailingRegistrationSentryFeature($this->app);
        $feature->exception = $exception;
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->expects('warning')
            ->with(Argument::all(static function (string $message, array $context) use ($exception): bool {
                return str_contains($message, 'failed during [register]')
                    && str_contains($message, 'effects applied before the failure remain in place')
                    && str_contains($message, 'will not be retried for this worker lifetime')
                    && $context === [
                        'feature' => FailingRegistrationSentryFeature::class,
                        'phase' => 'register',
                        'exception' => $exception,
                    ];
            }));
        $this->app->instance('log', $logger);
        $this->app->instance(FailingRegistrationSentryFeature::class, $feature);
        config()->set('sentry.features', [FailingRegistrationSentryFeature::class]);
        $provider = new InspectableSentryServiceProvider($this->app);

        $provider->registerFeaturesForTest();
        $provider->bootFeaturesForTest();

        $this->assertSame($feature, $this->app->make(FailingRegistrationSentryFeature::class));
        $this->assertTrue($feature->booted);
    }

    public function testLogChannelsUseTheConfiguredLevelAndRespectExistingChannels(): void
    {
        $explicitChannel = ['driver' => 'sentry', 'level' => 'error'];
        config([
            'sentry.logs_channel_level' => 'warning',
            'custom-sentry.logs_channel_level' => 'info',
            'logging.channels' => ['sentry' => $explicitChannel],
        ]);

        (new CustomRootInspectableSentryServiceProvider($this->app))->registerLogChannelsForTest();

        $this->assertSame($explicitChannel, config('logging.channels.sentry'));
        $this->assertSame(['driver' => 'sentry_logs', 'level' => 'info'], config('logging.channels.sentry_logs'));
    }

    public function testTracingMiddlewareHonorsDisabledAfterResponseContinuation(): void
    {
        $tracingConfig = config()->array('sentry.tracing');
        $tracingConfig['continue_after_response'] = false;
        $tracingConfig['missing_routes'] = true;

        $this->resetApplicationWithConfig([
            'sentry.traces_sample_rate' => 1.0,
            'sentry.tracing' => $tracingConfig,
        ]);
        $middleware = $this->app->make(TracingMiddleware::class);
        $request = Request::create('/test', 'GET');

        $response = $middleware->handle($request, static fn () => new Response('OK'));
        $middleware->terminate($request, $response);

        $this->assertSentryTransactionCount(1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCancellationDuringBeforeSendReachesCallingCoroutine(bool $wrappedCleanupFailure): void
    {
        $entered = new Channel(1);
        $gate = new Channel(1);
        $cleanupFailure = null;
        $caught = null;

        $this->getSentryClientFromContainer()->getOptions()->setBeforeSendCallback(
            static function () use ($entered, $gate, $wrappedCleanupFailure, &$cleanupFailure): ?Event {
                $entered->push(true);

                try {
                    if (! $gate->pop(1.0) && $gate->wasCanceled()) {
                        throw new CanceledException('Callback canceled.');
                    }
                } catch (CanceledException $exception) {
                    if ($wrappedCleanupFailure) {
                        $cleanupFailure = new RuntimeException('Callback cleanup failed.', previous: $exception);

                        throw $cleanupFailure;
                    }

                    throw $exception;
                }

                return null;
            },
        );

        $coroutineId = Coroutine::create(static function () use (&$caught): void {
            try {
                SentrySdk::getCurrentHub()->captureMessage('cancel me');
            } catch (Throwable $exception) {
                $caught = $exception;
            }
        });

        try {
            $this->assertTrue($entered->pop(1.0));
            $this->assertTrue(EngineCoroutine::cancelById($coroutineId));
            Coroutine::join([$coroutineId]);
        } finally {
            $entered->close();
            $gate->close();
        }

        if ($wrappedCleanupFailure) {
            $this->assertSame($cleanupFailure, $caught);
            $this->assertInstanceOf(CanceledException::class, $caught?->getPrevious());
        } else {
            $this->assertInstanceOf(CanceledException::class, $caught);
        }
    }

    /**
     * Create a temporary proxy file inside the application.
     */
    private function createProxyFile(): string
    {
        $this->proxyFile = base_path('bootstrap/cache/sentry-source.proxy.php');
        (new Filesystem)->put($this->proxyFile, '<?php');

        return realpath($this->proxyFile);
    }

    /**
     * Get the first in-app file of a backtrace that starts inside the proxy.
     */
    private function firstInAppFrameFileAfterProxyFrame(string $proxyFile): ?string
    {
        $frame = $this->app->make(BacktraceHelper::class)->findFirstInAppFrameForBacktrace([
            ['file' => $proxyFile, 'line' => 1, 'class' => SentryServiceProvider::class, 'function' => 'boot'],
            ['file' => __FILE__, 'line' => __LINE__, 'class' => SentryServiceProvider::class, 'function' => 'register'],
            ['class' => self::class, 'function' => __FUNCTION__],
        ]);

        return $frame?->getAbsoluteFilePath();
    }
}

class InspectableSentryServiceProvider extends SentryServiceProvider
{
    /**
     * Retrieve the user configuration for inspection.
     */
    public function userConfigForTest(): array
    {
        return $this->getUserConfig();
    }

    /**
     * Register middleware for inspection.
     */
    public function registerMiddlewareForTest(): void
    {
        $this->registerMiddleware();
    }

    /**
     * Register features for inspection.
     */
    public function registerFeaturesForTest(): void
    {
        $this->registerFeatures();
    }

    /**
     * Boot features for inspection.
     */
    public function bootFeaturesForTest(): void
    {
        $this->bootFeatures($this->isActive());
    }

    /**
     * Register the log channels for inspection.
     */
    public function registerLogChannelsForTest(): void
    {
        $this->registerLogChannels();
    }
}

class CustomRootInspectableSentryServiceProvider extends InspectableSentryServiceProvider
{
    public static string $abstract = 'custom-sentry';
}

class ConflictingSentryServiceProvider extends SentryServiceProvider
{
    public static string $abstract = 'custom-sentry';
}

class InspectableSentryFeature extends Feature
{
    /**
     * Indicate if the feature is applicable to the current environment.
     */
    public function isApplicable(): bool
    {
        return true;
    }

    /**
     * Determine if spans can be recorded.
     */
    public function canRecordSpansForTest(): bool
    {
        return $this->canRecordSpans();
    }

    /**
     * Determine if breadcrumbs can be recorded.
     */
    public function canRecordBreadcrumbsForTest(): bool
    {
        return $this->canRecordBreadcrumbs();
    }
}

class FailingRegistrationSentryFeature extends Feature
{
    public RuntimeException $exception;

    public bool $booted = false;

    /**
     * Indicate if the feature is applicable to the current environment.
     */
    public function isApplicable(): bool
    {
        return true;
    }

    /**
     * Register the feature in the environment.
     */
    public function register(): void
    {
        throw $this->exception;
    }

    /**
     * Set up the feature in the environment.
     */
    public function onBoot(): void
    {
        $this->booted = true;
    }
}
