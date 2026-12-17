<?php

declare(strict_types=1);

namespace Hypervel\Tests\OpenTelemetry\Tenancy;

use ArrayObject;
use Hypervel\Console\Command;
use Hypervel\Console\ConsoleServiceProvider;
use Hypervel\Contracts\Console\Kernel as ConsoleKernelContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\Job as QueueJob;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Grpc\GrpcOperationResult;
use Hypervel\Grpc\GrpcOperationRunner;
use Hypervel\Grpc\GrpcServiceProvider;
use Hypervel\Grpc\Integrations\Tenancy\Middleware\ResolveTenant as ResolveGrpcTenant;
use Hypervel\Grpc\ServerGrpcOperation;
use Hypervel\Grpc\Status;
use Hypervel\Grpc\StatusCode;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\HttpServer\Events\ResponseSent;
use Hypervel\OpenTelemetry\Contracts\ExporterFactory;
use Hypervel\OpenTelemetry\Facades\OpenTelemetry;
use Hypervel\OpenTelemetry\Instrumentation\ConsoleInstrumentation;
use Hypervel\OpenTelemetry\Instrumentation\GrpcInstrumentation;
use Hypervel\OpenTelemetry\Instrumentation\HttpServerInstrumentation;
use Hypervel\OpenTelemetry\Instrumentation\QueueInstrumentation;
use Hypervel\OpenTelemetry\Integrations\Tenancy\TenancyIntegration;
use Hypervel\OpenTelemetry\OpenTelemetryLifecycle;
use Hypervel\OpenTelemetry\OpenTelemetryManager;
use Hypervel\OpenTelemetry\OpenTelemetryServiceProvider;
use Hypervel\OpenTelemetry\Support\ExportScheduler;
use Hypervel\OpenTelemetry\Support\ProcessIdentity;
use Hypervel\Queue\Jobs\Job;
use Hypervel\Queue\NullQueue;
use Hypervel\Queue\Queue;
use Hypervel\Queue\Worker;
use Hypervel\Queue\WorkerOptions;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\Context as LogContext;
use Hypervel\Support\LazyCollection;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use Hypervel\Tenancy\Contracts\NotTenantAware;
use Hypervel\Tenancy\Contracts\TenantHeaderTrust;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantResolved;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\WithEnv;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\OpenTelemetry\Fixtures\RecordingExporterFactory;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextStorageInterface;
use OpenTelemetry\Context\ExecutionContextAwareInterface;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\Data\Metric;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Attribute\AsCommand;
use UnitEnum;

use function array_filter;
use function array_values;
use function base64_encode;
use function is_string;
use function serialize;

class OpenTelemetryTenancyIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    private bool $withTenancy = true;

    private bool $withGrpcHeaderRole = false;

    private bool $registerOtelFirst = false;

    private ?TenantRepository $tenantRepositoryOverride = null;

    /** @var array<string, mixed> */
    private array $extraConfig = [];

    private ?RecordingExporterFactory $exporters = null;

    private ?ContextStorageInterface $previousStorage = null;

    protected function setUp(): void
    {
        $this->previousStorage = Context::storage();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->shutdownTelemetry();

        if ($this->previousStorage instanceof ExecutionContextAwareInterface) {
            Context::setStorage($this->previousStorage);
        }

        parent::tearDown();
    }

    protected function getPackageProviders(Application $app): array
    {
        if (! $this->withTenancy) {
            return [
                GrpcServiceProvider::class,
                OpenTelemetryServiceProvider::class,
            ];
        }

        return $this->registerOtelFirst
            ? [
                GrpcServiceProvider::class,
                OpenTelemetryServiceProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ]
            : [
                GrpcServiceProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                OpenTelemetryServiceProvider::class,
            ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = [
            'tenancy.cache.store' => 'array',
            'queue.connections.memory-tenant' => [
                'driver' => 'sync',
                'central' => false,
            ],
            'queue.connections.memory-central' => [
                'driver' => 'sync',
                'central' => true,
            ],
            'opentelemetry.enabled' => true,
            'opentelemetry.traces.exporter' => 'memory',
            'opentelemetry.metrics.exporter' => 'memory',
            'opentelemetry.logs.exporter' => 'memory',
            'opentelemetry.exporters.memory' => ['driver' => 'memory'],
            'opentelemetry.instrumentation' => [],
            ...$this->extraConfig,
        ];

        if ($this->withGrpcHeaderRole) {
            $config['tenancy.roles.rpc'] = [
                'guard' => 'web',
                'requires_tenant' => false,
                'session' => null,
                'resolver' => 'header',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ];
            $app->instance(TenantHeaderTrust::class, new class implements TenantHeaderTrust {
                public function trusts(Request $request, string $tenantKey): bool
                {
                    return true;
                }
            });
        }

        if ($this->tenantRepositoryOverride !== null) {
            $app->instance(TenantRepository::class, $this->tenantRepositoryOverride);
        }

        $app->make('config')->set($config);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testHttpServerSpanGetsResolvedTenantAcrossProviderOrdersAndIgnoresChildExcludedAndCentralSpans(bool $otelFirst): void
    {
        $this->registerOtelFirst = $otelFirst;
        $this->extraConfig = [
            'opentelemetry.instrumentation' => [
                HttpServerInstrumentation::class => [
                    'enabled' => true,
                    'traces' => true,
                    'except_paths' => ['excluded/*'],
                ],
            ],
        ];
        $this->rebootAndBind(ProcessIdentity::eventWorker(0));

        $events = $this->app->make(Dispatcher::class);
        $role = $this->app->make(DomainRoleRegistry::class)->get('app');
        $tenantA = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');

        // Tenant request whose resolution happens inside a nested child span still stamps the HTTP server span only.
        $tenantRequest = Request::create('/projects', 'GET');
        $events->dispatch(new RequestReceived($tenantRequest, null));
        OpenTelemetry::trace('resolve-child', static function () use ($events, $tenantA, $role): void {
            $events->dispatch(new TenantResolved(
                $tenantA,
                new ResolutionOutcome($tenantA, 'domain', $role),
            ));
        });
        $events->dispatch(new ResponseSent($tenantRequest, new Response('ok', 200)));

        // Central request stays untagged.
        $centralRequest = Request::create('/health', 'GET');
        $events->dispatch(new RequestReceived($centralRequest, null));
        $events->dispatch(new ResponseSent($centralRequest, new Response('ok', 200)));

        // Excluded HTTP path must not fall back to Span::getCurrent() and mislabel an unrelated outer span.
        OpenTelemetry::trace('outer-ambient', static function () use ($events, $tenantA, $role): void {
            $excluded = Request::create('/excluded/ping', 'GET');
            $events->dispatch(new RequestReceived($excluded, null));
            $events->dispatch(new TenantResolved(
                $tenantA,
                new ResolutionOutcome($tenantA, 'domain', $role),
            ));
            $events->dispatch(new ResponseSent($excluded, new Response('ok', 200)));
        });

        $this->flushManager();

        $spans = $this->exporters->spanExporter->getSpans();
        $this->assertCount(4, $spans);

        $serverSpans = array_values(array_filter(
            $spans,
            static fn (SpanDataInterface $span): bool => $span->getName() === 'GET',
        ));
        $this->assertCount(2, $serverSpans);
        $this->assertSame($tenantA->id, $serverSpans[0]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
        $this->assertNull($serverSpans[1]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $resolveChild = $this->spanByName($spans, 'resolve-child');
        $this->assertNull($resolveChild->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $outerAmbient = $this->spanByName($spans, 'outer-ambient');
        $this->assertNull($outerAmbient->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $this->assertNoTenantResourceOrMetricAttributes($spans);
    }

    public function testGrpcServerSpanGetsResolvedTenantEvenUnderNestedChildSpanWithoutTenantMetrics(): void
    {
        $tenantA = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('findByKey')->with($tenantA->id)->returns($tenantA);
        $this->tenantRepositoryOverride = $tenants;
        $this->withGrpcHeaderRole = true;
        $this->extraConfig = [
            'opentelemetry.instrumentation' => [
                GrpcInstrumentation::class => [
                    'enabled' => true,
                    'traces' => true,
                ],
            ],
        ];
        $this->rebootAndBind(ProcessIdentity::eventWorker(0));

        $runner = $this->app->make(GrpcOperationRunner::class);
        $middleware = $this->app->make(ResolveGrpcTenant::class);

        // Tenant gRPC call with resolution wrapped in a child span stamps the gRPC server span, not the child.
        $handle = $runner->start(new ServerGrpcOperation('POST', '/example.Echo/Say', [], 'grpc', '127.0.0.1', 50051));
        try {
            $request = Request::create('/example.Echo/Say', 'POST', server: [
                'HTTP_HOST' => 'grpc.test',
                'HTTP_X_TENANT' => $tenantA->id,
            ]);
            OpenTelemetry::trace('grpc-resolve-child', static function () use ($middleware, $request): void {
                $middleware->handle($request, static fn (): string => 'ok', 'rpc');
            });
            $handle->finish(new GrpcOperationResult(new Status(StatusCode::Ok), null, 1));
        } finally {
            $this->app->make(TenancyManager::class)->forgetTenant();
        }

        // Subsequent central gRPC call stays untagged and has no stale context from the first call.
        $centralHandle = $runner->start(new ServerGrpcOperation('POST', '/example.Echo/Ping', [], 'grpc', '127.0.0.1', 50051));
        $centralHandle->finish(new GrpcOperationResult(new Status(StatusCode::Ok), null, 1));

        $this->flushManager();

        $spans = $this->exporters->spanExporter->getSpans();
        $this->assertSame(
            $tenantA->id,
            $this->spanByName($spans, 'example.Echo/Say')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE),
        );
        $this->assertNull(
            $this->spanByName($spans, 'grpc-resolve-child')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE),
        );
        $this->assertNull(
            $this->spanByName($spans, 'example.Echo/Ping')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE),
        );

        $this->assertNoTenantResourceOrMetricAttributes($spans);
    }

    public function testQueueProducerAndConsumerSpansRecordOnlyEffectiveTenantWithoutTenantMetrics(): void
    {
        $tenantA = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('findByKey')->with($tenantA->id)->returns($tenantA);
        $this->tenantRepositoryOverride = $tenants;
        $this->extraConfig = [
            'opentelemetry.instrumentation' => [
                QueueInstrumentation::class => [
                    'enabled' => true,
                    'traces' => true,
                ],
            ],
        ];
        $this->rebootAndBind(ProcessIdentity::eventWorker(0));

        $tenancy = $this->app->make(TenancyManager::class);
        $tenantQueue = new OtelRecordingQueue($this->app, 'memory-tenant');
        $centralQueue = new OtelRecordingQueue($this->app, 'memory-central');

        $tenancy->setTenant($tenantA);
        $tenantQueue->push(new OtelTenantJob, '', 'emails');
        $tenantQueue->push(new OtelNotTenantAwareJob, '', 'system');
        $centralQueue->push(new OtelTenantJob, '', 'central');

        $tenancy->forgetTenant();
        $tenantQueue->push(new OtelTenantJob, '', 'central-no-tenant');

        $worker = new Worker(
            $this->app->make('queue'),
            $this->app->make(Dispatcher::class),
            $this->app->make(ExceptionHandler::class),
            static fn (): bool => false,
        );

        foreach ([
            ['memory-tenant', 'emails', $tenantQueue->payloads[0]],
            ['memory-tenant', 'system', $tenantQueue->payloads[1]],
            ['memory-central', 'central', $centralQueue->payloads[0]],
            ['memory-tenant', 'central-no-tenant', $tenantQueue->payloads[2]],
        ] as [$connection, $queueName, $rawPayload]) {
            $worker->process($connection, new OtelInMemoryJob($this->app, $rawPayload, $connection, $queueName), new WorkerOptions);
        }

        $this->flushManager();

        $spans = $this->exporters->spanExporter->getSpans();

        $this->assertSame($tenantA->id, $this->spanByName($spans, 'enqueue emails')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
        $this->assertSame($tenantA->id, $this->spanByName($spans, 'process emails')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $this->assertNull($this->spanByName($spans, 'enqueue system')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
        $this->assertNull($this->spanByName($spans, 'process system')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $this->assertNull($this->spanByName($spans, 'enqueue central')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
        $this->assertNull($this->spanByName($spans, 'process central')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $this->assertNull($this->spanByName($spans, 'enqueue central-no-tenant')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
        $this->assertNull($this->spanByName($spans, 'process central-no-tenant')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

        $this->assertNoTenantResourceOrMetricAttributes($spans);
    }

    public function testConsoleSpansTagSingleTenantAndNestedCommandsWithoutStampingAllTenantsOrBreakingLifecycle(): void
    {
        $tenantA = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d1');
        $tenantB = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d2');
        $tenantC = $this->makeTenant('019bf7ad-4dbc-7a5c-b971-ea427aa542d3');

        $allTenantsBuilder = Double::for(Builder::class)->strict();
        $allTenantsBuilder->expects('lazyById')->times(2)->returns(LazyCollection::make([$tenantA, $tenantB]));
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('findByKeyOrSlug')->with($tenantA->id)->times(2)->returns($tenantA);
        $tenants->expects('findByKeyOrSlug')->with('missing')->returns(null);
        $tenants->expects('tenantSelection')->with(false)->times(2)->returns($allTenantsBuilder);
        $this->tenantRepositoryOverride = $tenants;

        $this->extraConfig = [
            'opentelemetry.log_context.enabled' => true,
            'opentelemetry.instrumentation' => [
                ConsoleInstrumentation::class => [
                    'enabled' => true,
                    'traces' => true,
                    'commands' => ['*'],
                    'except' => ['otel:excluded'],
                ],
            ],
        ];
        $this->rebootApplication();

        $encodedStartupContext = base64_encode(serialize([
            'data' => ['hydrated' => serialize('yes')],
            'hidden' => [],
        ]));
        $restoreEnv = (new WithEnv('__HYPERVEL_CONTEXT', $encodedStartupContext))($this->app);

        try {
            (new ConsoleServiceProvider($this->app))->boot($this->app->make(Dispatcher::class));

            $this->registerMemoryExporter();
            $this->app->make(OpenTelemetryLifecycle::class)->startCli();

            $directObservations = new ArrayObject;
            $schedulerAfterMissingChild = new ArrayObject;
            $kernel = $this->app->make(ConsoleKernelContract::class);
            $kernel->registerCommand(new OtelDirectTenantCommand($directObservations));
            $kernel->registerCommand(new OtelNestedConsoleCommand);
            $kernel->registerCommand(new OtelExcludedConsoleCommand);
            $kernel->registerCommand(new OtelZeroHandlerOuterCommand($schedulerAfterMissingChild));

            // First command triggers the real one-shot ConsoleServiceProvider hydration on BeforeHandle.
            $this->assertSame(Command::SUCCESS, Artisan::call('otel:direct-tenant', [
                '--tenant' => $tenantA->id,
            ]));

            $this->assertSame(Command::SUCCESS, Artisan::call('tenants:run', [
                '--tenant' => $tenantA->id,
                'artisan_command' => ['otel:nested'],
            ]));

            $tenancy = $this->app->make(TenancyManager::class);
            $tenancy->setTenant($tenantC);
            $this->assertSame(Command::SUCCESS, Artisan::call('tenants:run', [
                '--all-tenants' => true,
                'artisan_command' => ['otel:nested'],
            ]));
            $this->assertSame($tenantC->id, $tenancy->tenantKey());
            $tenancy->forgetTenant();

            $this->assertSame(Command::SUCCESS, Artisan::call('tenants:run', [
                '--all-tenants' => true,
                'artisan_command' => ['otel:excluded'],
            ]));

            $this->assertSame(Command::SUCCESS, Artisan::call('otel:zero-outer'));
            $this->assertSame([true], $schedulerAfterMissingChild->getArrayCopy());
            $this->assertFalse($this->app->make(ExportScheduler::class)->isRunning());

            $this->flushManager();

            $spans = $this->exporters->spanExporter->getSpans();
            $directSpan = $this->spanByName($spans, 'otel:direct-tenant');
            $this->assertSame($tenantA->id, $directSpan->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $this->assertSame([[
                'trace_id' => $directSpan->getTraceId(),
                'span_id' => $directSpan->getSpanId(),
                'hydrated' => 'yes',
                'tenant' => $tenantA->id,
            ]], $directObservations->getArrayCopy());

            $tenantsRunSpans = array_values(array_filter(
                $spans,
                static fn (SpanDataInterface $span): bool => $span->getName() === 'tenants:run',
            ));
            $nestedSpans = array_values(array_filter(
                $spans,
                static fn (SpanDataInterface $span): bool => $span->getName() === 'otel:nested',
            ));
            $excludedSpans = array_values(array_filter(
                $spans,
                static fn (SpanDataInterface $span): bool => $span->getName() === 'otel:excluded',
            ));

            $this->assertCount(4, $tenantsRunSpans);
            $this->assertSame($tenantA->id, $tenantsRunSpans[0]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $this->assertNull($tenantsRunSpans[1]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $this->assertNull($tenantsRunSpans[2]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $this->assertNull($tenantsRunSpans[3]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

            $this->assertCount(3, $nestedSpans);
            $this->assertSame($tenantA->id, $nestedSpans[0]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $this->assertSame($tenantA->id, $nestedSpans[1]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $this->assertSame($tenantB->id, $nestedSpans[2]->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));

            $this->assertSame([], $excludedSpans);
            $this->assertNull(
                $this->spanByName($spans, 'otel:zero-outer')->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE),
            );
            $this->assertNoTenantResourceOrMetricAttributes($spans);
        } finally {
            $restoreEnv();
        }
    }

    public function testStandaloneOpenTelemetryWithoutTenancyLeavesIntegrationUnbound(): void
    {
        $this->withTenancy = false;
        $this->rebootAndBind(ProcessIdentity::cli());

        $this->assertFalse($this->app->bound(TenancyIntegration::class));
        $this->assertInstanceOf(ConsoleInstrumentation::class, $this->app->make(ConsoleInstrumentation::class));
        $this->assertInstanceOf(QueueInstrumentation::class, $this->app->make(QueueInstrumentation::class));
        $this->assertInstanceOf(GrpcInstrumentation::class, $this->app->make(GrpcInstrumentation::class));
    }

    private function rebootAndBind(ProcessIdentity $identity): void
    {
        $this->rebootApplication();
        $this->registerMemoryExporter();
        $this->app->make(OpenTelemetryManager::class)->bind($identity);
    }

    private function registerMemoryExporter(): void
    {
        $this->exporters = new RecordingExporterFactory;
        $this->app->make(OpenTelemetryManager::class)->extend(
            'memory',
            fn (): ExporterFactory => $this->exporters,
        );
    }

    private function rebootApplication(): void
    {
        $this->shutdownTelemetry();
        Queue::flushState();
        $this->refreshApplication();
    }

    private function shutdownTelemetry(): void
    {
        if ($this->app !== null && $this->app->bound(OpenTelemetryManager::class)) {
            $this->app->make(ExportScheduler::class)->shutdown();
        }
    }

    private function flushManager(): void
    {
        $this->app->make(OpenTelemetryManager::class)->flush();
    }

    private function makeTenant(string $id): Tenant
    {
        return (new Tenant)->forceFill([
            'id' => $id,
            'status' => TenantStatus::Active,
        ]);
    }

    /**
     * @param list<SpanDataInterface> $spans
     */
    private function spanByName(array $spans, string $name): SpanDataInterface
    {
        foreach ($spans as $span) {
            if ($span->getName() === $name) {
                return $span;
            }
        }

        $this->fail("Expected span [{$name}] was not exported.");
    }

    /**
     * @param list<SpanDataInterface> $spans
     */
    private function assertNoTenantResourceOrMetricAttributes(array $spans): void
    {
        foreach ($spans as $span) {
            $this->assertNull($span->getResource()->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
        }

        /** @var Metric $metric */
        foreach ($this->exporters->metricExporter->collect() as $metric) {
            $this->assertNull($metric->resource->getAttributes()->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
            $data = $metric->data;

            if ($data instanceof Histogram || $data instanceof Sum) {
                foreach ($data->dataPoints as $point) {
                    $this->assertNull($point->attributes->get(TenancyIntegration::TENANT_ID_ATTRIBUTE));
                }
            }
        }
    }
}

class OtelRecordingQueue extends NullQueue
{
    /** @var list<string> */
    public array $payloads = [];

    public function __construct(Application $app, string $connectionName)
    {
        $this->setContainer($app);
        $this->setConnectionName($connectionName);
    }

    public function push(object|string $job, mixed $data = '', UnitEnum|string|null $queue = null): mixed
    {
        $queue = $this->normalizeQueue($queue);

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $queue ?? 'default', $data),
            $queue ?? 'default',
            null,
            function (Queue $owner, string $payload): string {
                $this->payloads[] = $payload;

                return $payload;
            },
        );
    }
}

class OtelInMemoryJob extends Job implements QueueJob
{
    public function __construct(
        Application $container,
        private readonly string $rawBody,
        string $connectionName,
        string $queue,
    ) {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
    }

    public function getJobId(): string
    {
        return (string) ($this->payload()['uuid'] ?? 'job-1');
    }

    public function getRawBody(): string
    {
        return $this->rawBody;
    }

    public function attempts(): int
    {
        return 1;
    }
}

class OtelTenantJob
{
    public function handle(): void
    {
    }
}

class OtelNotTenantAwareJob implements NotTenantAware
{
    public function handle(): void
    {
    }
}

#[AsCommand(name: 'otel:direct-tenant')]
class OtelDirectTenantCommand extends Command
{
    use TenantAwareCommand;

    protected ?string $signature = 'otel:direct-tenant';

    /**
     * @param ArrayObject<int, array<string, ?string>> $observations
     */
    public function __construct(
        private readonly ArrayObject $observations,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $traceId = LogContext::get('trace_id');
        $spanId = LogContext::get('span_id');
        $hydrated = LogContext::get('hydrated');
        $tenant = LogContext::get(TenancyManager::LOG_CONTEXT_KEY);
        $this->observations->append([
            'trace_id' => is_string($traceId) ? $traceId : null,
            'span_id' => is_string($spanId) ? $spanId : null,
            'hydrated' => is_string($hydrated) ? $hydrated : null,
            'tenant' => is_string($tenant) ? $tenant : null,
        ]);

        return self::SUCCESS;
    }
}

#[AsCommand(name: 'otel:nested')]
class OtelNestedConsoleCommand extends Command
{
    protected ?string $signature = 'otel:nested';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}

#[AsCommand(name: 'otel:excluded')]
class OtelExcludedConsoleCommand extends Command
{
    protected ?string $signature = 'otel:excluded';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}

#[AsCommand(name: 'otel:zero-outer')]
class OtelZeroHandlerOuterCommand extends Command
{
    protected ?string $signature = 'otel:zero-outer';

    /**
     * @param ArrayObject<int, bool> $schedulerAfterChild
     */
    public function __construct(
        private readonly ArrayObject $schedulerAfterChild,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->call('tenants:run', [
            '--tenant' => 'missing',
            'artisan_command' => ['otel:nested'],
        ]);
        $this->schedulerAfterChild->append($this->getHypervel()->make(ExportScheduler::class)->isRunning());

        return self::SUCCESS;
    }
}
