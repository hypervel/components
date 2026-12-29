<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Concurrency\Console\InvokeSerializedClosureCommand;
use Hypervel\Concurrency\SerializedClosureResult;
use Hypervel\Console\Command;
use Hypervel\Console\CommandMutex;
use Hypervel\Console\ConsoleServiceProvider;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\AfterHandle;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Console\Events\BeforeHandle;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Isolatable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Queue\SyncQueue;
use Hypervel\Support\Facades\Context;
use Hypervel\Support\LazyCollection;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\WithEnv;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Laravel\SerializableClosure\SerializableClosure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Tester\CommandTester;

use function array_keys;
use function base64_encode;
use function Hypervel\Support\defer;
use function serialize;
use function ucfirst;

class TenantAwareCommandTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Assert the concern adds tenant-selection options to the command definition.
     */
    public function testAddsTenantSelectionOptions(): void
    {
        $command = new TenantAwareCommandFixture;
        $definition = $command->getDefinition();

        $this->assertTrue($definition->hasOption('tenant'));
        $this->assertTrue($definition->hasOption('all-tenants'));
        $this->assertTrue($definition->getOption('tenant')->isValueRequired());
        $this->assertFalse($definition->getOption('all-tenants')->acceptValue());
    }

    /**
     * Assert exactly one tenant selection option is required.
     */
    public function testRequiresExactlyOneTenantSelectionOption(): void
    {
        $manager = $this->manager();
        $command = $this->newCommand($manager);
        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString(
            'Specify exactly one of --tenant or --all-tenants.',
            $tester->getDisplay(),
        );

        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute([
            '--tenant' => 'acme',
            '--all-tenants' => true,
        ]));
        $this->assertStringContainsString(
            'Specify exactly one of --tenant or --all-tenants.',
            $tester->getDisplay(),
        );
        $this->assertSame([], $command->visited);
    }

    /**
     * Assert a single tenant resolves through the operator lookup and restores the caller.
     */
    public function testRunsForOneTenantAndRestoresTheCaller(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $caller = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781501', 'caller');
        $target = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781502', 'acme');
        $manager->setTenant($caller);
        $repository->expects('findByKeyOrSlug')
            ->with($target->id)
            ->returns($target);
        $command = $this->newCommand($manager, $repository);
        $tester = new CommandTester($command);

        $status = $tester->execute(['--tenant' => $target->id]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([$target->id], $command->visited);
        $this->assertSame($caller, $manager->tenant());
    }

    /**
     * Assert a single tenant resolves by its public slug.
     */
    public function testResolvesBySlug(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $target = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781503', 'acme');
        $repository->expects('findByKeyOrSlug')
            ->with('acme')
            ->returns($target);
        $command = $this->newCommand($manager, $repository);
        $tester = new CommandTester($command);

        $status = $tester->execute(['--tenant' => 'acme']);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([$target->id], $command->visited);
        $this->assertNull($manager->tenant());
    }

    /**
     * Assert an unknown tenant fails without executing the command.
     */
    public function testUnknownTenantFailsClosed(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $repository->expects('findByKeyOrSlug')
            ->with('missing')
            ->returns(null);
        $command = $this->newCommand($manager, $repository);
        $tester = new CommandTester($command);
        $events = [
            BeforeExecute::class => 0,
            BeforeHandle::class => 0,
            AfterHandle::class => 0,
            AfterExecute::class => 0,
        ];

        foreach (array_keys($events) as $event) {
            $this->app->make(Dispatcher::class)->listen(
                $event,
                static function () use (&$events, $event): void {
                    ++$events[$event];
                },
            );
        }

        $status = $tester->execute(['--tenant' => 'missing']);

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame([], $command->visited);
        $this->assertSame(1, $events[BeforeExecute::class]);
        $this->assertSame(0, $events[BeforeHandle::class]);
        $this->assertSame(0, $events[AfterHandle::class]);
        $this->assertSame(1, $events[AfterExecute::class]);
        $this->assertStringContainsString(
            'Tenant [missing] was not found.',
            $tester->getDisplay(),
        );
    }

    /**
     * Assert all-tenant execution continues, aggregates failures, and resets status.
     */
    public function testRunsForEveryCustomerAndAggregatesFailures(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $caller = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781504', 'caller');
        $first = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781505', 'first');
        $second = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781506', 'second');
        $third = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781507', 'third');
        $builder = Double::for(Builder::class)->strict();
        $builder->expects('lazyById')
            ->returns(LazyCollection::make([$first, $second, $third]));
        $repository->expects('tenantSelection')
            ->with(false)
            ->returns($builder);
        $manager->setTenant($caller);
        $command = $this->newCommand($manager);
        $deferred = [];
        defer(function () use (&$deferred, $manager): void {
            $deferred[] = ['outer', $manager->tenantKey()];
        }, 'ordinary');
        $command->onTenant = static function () use (&$deferred, $manager): void {
            defer(function () use (&$deferred, $manager): void {
                $deferred[] = ['ordinary', $manager->tenantKey()];
                defer(function () use (&$deferred, $manager): void {
                    $deferred[] = ['nested', $manager->tenantKey()];
                });
            }, 'ordinary');
            defer(function () use (&$deferred, $manager): void {
                $deferred[] = ['always', $manager->tenantKey()];
            })->always();
        };
        $command->statuses[$first->id] = 7;
        $command->throwFor = $second->id;
        $tester = new CommandTester($command);

        $status = $tester->execute(['--all-tenants' => true]);
        $display = $tester->getDisplay();

        defer()->invoke();
        $this->assertSame([
            ['always', $first->id],
            ['always', $second->id],
            ['ordinary', $third->id],
            ['always', $third->id],
            ['nested', $third->id],
            ['outer', $caller->id],
        ], $deferred);
        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame(
            [$first->id, $second->id, $third->id],
            $command->visited,
        );
        $this->assertSame($caller, $manager->tenant());
        $this->assertStringContainsString(
            "Tenant [{$first->id}] exited with status [7].",
            $display,
        );
        $this->assertStringContainsString(
            "Tenant [{$second->id}] failed: Tenant command failed.",
            $display,
        );
        $this->assertStringContainsString(
            'Processed 3 tenants: 1 succeeded, 2 failed.',
            $display,
        );
    }

    /**
     * Assert a multi-tenant run shares invocation-wide command phases.
     */
    public function testAllTenantRunSharesInvocationWideCommandPhases(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $first = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781508', 'first');
        $second = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781509', 'second');
        $builder = Double::for(Builder::class)->strict();
        $builder->expects('lazyById')
            ->returns(LazyCollection::make([$first, $second]));
        $repository->expects('tenantSelection')
            ->with(false)
            ->returns($builder);
        $this->app->instance(TenancyManager::class, $manager);
        $command = new IsolatedTenantAwareCommandFixture;
        $command->setHypervel($this->app);
        $mutex = Double::for(CommandMutex::class)->strict();
        $lock = Double::for(Lock::class)->strict();
        $mutex->expects('acquire')->with(Argument::same($command))->returns($lock);
        $lock->expects('release')->returns(true);
        $this->app->instance(CommandMutex::class, $mutex);
        $events = [
            BeforeExecute::class => 0,
            BeforeHandle::class => 0,
            AfterHandle::class => 0,
            AfterExecute::class => 0,
        ];

        foreach (array_keys($events) as $event) {
            $this->app->make(Dispatcher::class)->listen(
                $event,
                static function () use (&$events, $event): void {
                    ++$events[$event];
                },
            );
        }

        $status = (new CommandTester($command))->execute([
            '--all-tenants' => true,
            '--isolated' => true,
        ]);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertSame([$first->id, $second->id], $command->visited);
        $this->assertSame(1, $events[BeforeExecute::class]);
        $this->assertSame(2, $events[BeforeHandle::class]);
        $this->assertSame(2, $events[AfterHandle::class]);
        $this->assertSame(1, $events[AfterExecute::class]);
    }

    /**
     * Assert a manually failed tenant handler does not stop the batch.
     */
    public function testAllTenantRunContinuesAfterAHandlerFailsManually(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);
        $first = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781510', 'first');
        $second = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781511', 'second');
        $builder = Double::for(Builder::class)->strict();
        $builder->expects('lazyById')
            ->returns(LazyCollection::make([$first, $second]));
        $repository->expects('tenantSelection')
            ->with(false)
            ->returns($builder);
        $command = $this->newCommand($manager);
        $command->failFor = $first->id;
        $tester = new CommandTester($command);
        $events = [
            BeforeHandle::class => 0,
            AfterHandle::class => 0,
            AfterExecute::class => 0,
        ];

        foreach (array_keys($events) as $event) {
            $this->app->make(Dispatcher::class)->listen(
                $event,
                static function () use (&$events, $event): void {
                    ++$events[$event];
                },
            );
        }

        $status = $tester->execute(['--all-tenants' => true]);
        $display = $tester->getDisplay();

        $this->assertSame(Command::FAILURE, $status);
        $this->assertSame([$first->id, $second->id], $command->visited);
        $this->assertSame(2, $events[BeforeHandle::class]);
        $this->assertSame(1, $events[AfterHandle::class]);
        $this->assertSame(1, $events[AfterExecute::class]);
        $this->assertStringContainsString(
            'Tenant command failed manually.',
            $display,
        );
        $this->assertStringContainsString(
            "Tenant [{$first->id}] exited with status [1].",
            $display,
        );
        $this->assertStringContainsString(
            'Processed 2 tenants: 1 succeeded, 1 failed.',
            $display,
        );
    }

    #[DataProvider('startupHydrationParentContexts')]
    public function testStartupContextHydrationPreservesSelectedTenant(bool $parentHasTenant, bool $allTenants): void
    {
        $parent = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781520', 'parent');
        $first = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781521', 'beta');
        $second = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781522', 'gamma');
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = $this->manager($repository);

        if ($allTenants) {
            $builder = Double::for(Builder::class)->strict();
            $builder->expects('lazyById')
                ->returns(LazyCollection::make([$first, $second]));
            $repository->expects('tenantSelection')
                ->with(false)
                ->returns($builder);
        } else {
            $repository->expects('findByKeyOrSlug')
                ->with('beta')
                ->returns($first);
        }

        $startupData = ['trace_id' => serialize('trace-123')];

        if ($parentHasTenant) {
            $startupData[TenancyManager::LOG_CONTEXT_KEY] = serialize($parent->id);
        }

        $encoded = base64_encode(serialize([
            'data' => $startupData,
            'hidden' => ['secret' => serialize('top-secret')],
        ]));
        $restoreEnv = (new WithEnv('__HYPERVEL_CONTEXT', $encoded))($this->app);

        try {
            (new ConsoleServiceProvider($this->app))->boot($this->app->make(Dispatcher::class));

            $hydratedObservations = [];
            Context::hydrated(static function (ContextRepository $context) use (&$hydratedObservations): void {
                $hydratedObservations[] = [
                    $context->get(TenancyManager::LOG_CONTEXT_KEY),
                    $context->get('trace_id'),
                    $context->getHidden('secret'),
                ];
            });

            $queue = new TenantAwarePayloadRecordingQueue;
            $queue->setContainer($this->app);
            $queue->setConnectionName('sync');
            $dispatched = [];
            $command = $this->newCommand($manager, $repository);
            $command->onTenant = static function () use ($queue, &$dispatched): void {
                $payload = $queue->capturePayload(new stdClass);
                $dispatched[] = [
                    'tenant' => JobContext::value($payload, TenancyManager::LOG_CONTEXT_KEY),
                    'trace' => JobContext::value($payload, 'trace_id'),
                    'secret' => JobContext::hidden($payload, 'secret'),
                ];
            };

            $status = (new CommandTester($command))->execute(
                $allTenants ? ['--all-tenants' => true] : ['--tenant' => 'beta'],
            );

            $this->assertSame(Command::SUCCESS, $status);
            $this->assertSame([[$first->id, 'trace-123', 'top-secret']], $hydratedObservations);
            $expected = [[
                'tenant' => $first->id,
                'trace' => 'trace-123',
                'secret' => 'top-secret',
            ]];

            if ($allTenants) {
                $expected[] = [
                    'tenant' => $second->id,
                    'trace' => 'trace-123',
                    'secret' => 'top-secret',
                ];
            }

            $this->assertSame($expected, $dispatched);
        } finally {
            $restoreEnv();
        }
    }

    /**
     * Supply parent startup contexts and target selection modes.
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function startupHydrationParentContexts(): iterable
    {
        yield 'single tenant with parent tenant' => [true, false];
        yield 'single tenant with trace-only parent' => [false, false];
        yield 'all tenants with parent tenant' => [true, true];
        yield 'all tenants with trace-only parent' => [false, true];
    }

    public function testStartupContextHydrationStripsParentTenantForCentralProcessDriverCommand(): void
    {
        $parent = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781523', 'parent');
        $encoded = base64_encode(serialize([
            'data' => [
                TenancyManager::LOG_CONTEXT_KEY => serialize($parent->id),
                'trace_id' => serialize('trace-process'),
            ],
            'hidden' => [
                'secret' => serialize('process-secret'),
            ],
        ]));
        $key = 'process-driver-envelope-key';
        $restoreContext = (new WithEnv('__HYPERVEL_CONTEXT', $encoded))($this->app);
        $restoreKey = (new WithEnv(SerializedClosureResult::KEY_ENVIRONMENT_VARIABLE, $key))($this->app);

        try {
            (new ConsoleServiceProvider($this->app))->boot($this->app->make(Dispatcher::class));

            $hydratedTenant = 'unset';
            Context::hydrated(static function (ContextRepository $context) use (&$hydratedTenant): void {
                $hydratedTenant = $context->get(TenancyManager::LOG_CONTEXT_KEY);
            });

            $command = new InvokeSerializedClosureCommand;
            $command->setHypervel($this->app);
            $closure = static function (): array {
                $app = Container::getInstance();
                $tenancy = $app->make(TenancyManager::class);
                $queue = new TenantAwarePayloadRecordingQueue;
                $queue->setContainer($app);
                $queue->setConnectionName('sync');
                $payload = $queue->capturePayload(new stdClass);

                return [
                    'active_tenant' => $tenancy->tenantKey(),
                    'context_tenant' => Context::get(TenancyManager::LOG_CONTEXT_KEY),
                    'trace_id' => Context::get('trace_id'),
                    'secret' => Context::getHidden('secret'),
                    'payload_tenant' => JobContext::value($payload, TenancyManager::LOG_CONTEXT_KEY),
                    'payload_trace' => JobContext::value($payload, 'trace_id'),
                    'payload_secret' => JobContext::hidden($payload, 'secret'),
                ];
            };

            $tester = new CommandTester($command);
            $status = $tester->execute([
                'code' => serialize(new SerializableClosure($closure)),
            ]);

            $this->assertSame(Command::SUCCESS, $status);
            $this->assertNull($hydratedTenant);
            $this->assertSame([
                'active_tenant' => null,
                'context_tenant' => null,
                'trace_id' => 'trace-process',
                'secret' => 'process-secret',
                'payload_tenant' => null,
                'payload_trace' => 'trace-process',
                'payload_secret' => 'process-secret',
            ], SerializedClosureResult::decode(
                SerializedClosureResult::parseEnvelope($tester->getDisplay(), $key),
            ));
        } finally {
            $restoreKey();
            $restoreContext();
        }
    }

    /**
     * Create a command using the supplied manager.
     */
    protected function newCommand(
        TenancyManager $manager,
        ?TenantRepository $repository = null,
    ): TenantAwareCommandFixture {
        $this->app->instance(TenancyManager::class, $manager);

        if ($repository !== null) {
            $this->app->instance(TenantRepository::class, $repository);
        }

        $command = new TenantAwareCommandFixture;
        $command->setHypervel($this->app);

        return $command;
    }

    /**
     * Create a tenancy manager.
     */
    protected function manager(
        ?TenantRepository $repository = null,
    ): TenancyManager {
        return new TenancyManager(
            $repository ?? Double::for(TenantRepository::class)->strict(),
            Double::for(Repository::class)->strict(),
            new Container,
        );
    }

    /**
     * Create a hydrated tenant fixture.
     */
    protected function tenant(string $id, string $slug): Tenant
    {
        return (new Tenant)
            ->newInstance([], true)
            ->setRawAttributes([
                'id' => $id,
                'name' => ucfirst($slug),
                'slug' => $slug,
                'status' => TenantStatus::Active->value,
                'settings' => '{}',
            ], true);
    }
}

class TenantAwareCommandFixture extends Command
{
    use TenantAwareCommand;

    protected ?string $name = 'tenancy:test-aware';

    /** @var list<string> */
    public array $visited = [];

    /** @var array<string, int> */
    public array $statuses = [];

    public ?Closure $onTenant = null;

    public ?string $throwFor = null;

    public ?string $failFor = null;

    /**
     * Execute the command.
     */
    public function handle(TenancyManager $tenancy): int
    {
        $tenantKey = $tenancy->tenantKey()
            ?? throw new RuntimeException('Tenant context was not established.');
        $this->visited[] = $tenantKey;
        if ($this->onTenant !== null) {
            ($this->onTenant)();
        }

        if ($tenantKey === $this->throwFor) {
            throw new RuntimeException('Tenant command failed.');
        }

        if ($tenantKey === $this->failFor) {
            $this->fail('Tenant command failed manually.');
        }

        return $this->statuses[$tenantKey] ?? self::SUCCESS;
    }
}

class IsolatedTenantAwareCommandFixture extends TenantAwareCommandFixture implements Isolatable
{
    protected ?string $name = 'tenancy:test-aware-isolated';
}

class TenantAwarePayloadRecordingQueue extends SyncQueue
{
    public function capturePayload(object $job): array
    {
        return $this->createPayloadArray($job, null);
    }
}
