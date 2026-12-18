<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Tenancy;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Console\Command;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Sentry\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Support\LazyCollection;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionFunction;
use ReflectionProperty;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Tester\CommandTester;

use function array_filter;
use function array_values;
use function Hypervel\Coroutine\parallel;

class SentryIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    private bool $registerSentryFirst = false;

    /** @var array<string, mixed> */
    private array $extraConfig = [];

    protected function getPackageProviders(Application $app): array
    {
        return $this->registerSentryFirst
            ? [
                SentryServiceProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ]
            : [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                SentryServiceProvider::class,
            ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'tenancy.cache.store' => 'array',
            ...$this->extraConfig,
        ]);
    }

    public function testRegistersOneProcessLifetimeProcessor(): void
    {
        $this->assertCount(1, $this->tenancyProcessors());

        $integration = $this->app->make(TenancyIntegration::class);
        $integration->boot();
        $integration->boot();

        $this->assertCount(1, $this->tenancyProcessors());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTagsEventsFromTheCurrentAndInheritedTenantFramesInBothProviderOrders(bool $sentryFirst): void
    {
        $this->registerSentryFirst = $sentryFirst;
        $this->refreshApplication();

        $centralEvent = $this->applyThroughCurrentHub(Event::createEvent());
        $this->assertArrayNotHasKey('tenant', $centralEvent->getTags());

        $tenant = (new Tenant)->forceFill([
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'status' => TenantStatus::Active,
        ]);
        $this->app->make(TenancyManager::class)->setTenant($tenant);

        $event = $this->applyThroughCurrentHub(Event::createEvent());
        $this->assertSame($tenant->id, $event->getTags()['tenant']);

        [$childTags] = parallel([
            fn (): array => $this
                ->applyThroughCurrentHub(Event::createEvent())
                ->getTags(),
        ]);

        $this->assertSame(
            ['tenant' => $tenant->id],
            $childTags,
        );
    }

    public function testRespectsConfigOptOutAndCustomSentryConfigRoot(): void
    {
        $tenant = (new Tenant)->forceFill([
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'status' => TenantStatus::Active,
        ]);

        $this->app->make(TenancyManager::class)->setTenant($tenant);
        config()->set('sentry.tenancy.tag_events', false);

        $disabled = $this->applyThroughCurrentHub(Event::createEvent());
        $this->assertArrayNotHasKey('tenant', $disabled->getTags());

        $originalAbstract = SentryServiceProvider::$abstract;

        try {
            SentryServiceProvider::$abstract = 'custom-sentry';
            $this->extraConfig = ['custom-sentry.tenancy.tag_events' => false];
            $this->refreshApplication();

            $this->app->make(TenancyManager::class)->setTenant($tenant);

            $customDisabled = $this->applyThroughCurrentHub(Event::createEvent());
            $this->assertArrayNotHasKey('tenant', $customDisabled->getTags());

            config()->set('custom-sentry.tenancy.tag_events', true);

            $customEnabled = $this->applyThroughCurrentHub(Event::createEvent());
            $this->assertSame($tenant->id, $customEnabled->getTags()['tenant']);
        } finally {
            SentryServiceProvider::$abstract = $originalAbstract;
        }
    }

    public function testSurvivesReplacementContainersWithoutTenancyOrSentryConfiguration(): void
    {
        $this->assertCount(1, $this->tenancyProcessors());

        $unbound = new Container;
        $configured = new Container;
        $configured->instance('config', new Repository);

        $tenancyOnly = new Container;
        $tenancyOnly->instance(TenancyManager::class, $this->app->make(TenancyManager::class));

        foreach ([$unbound, $configured, $tenancyOnly] as $replacement) {
            Container::setInstance($replacement);

            try {
                $event = $this->applyThroughCurrentHub(
                    Event::createEvent(),
                );
            } finally {
                Container::setInstance($this->app);
            }

            $this->assertArrayNotHasKey(
                'tenant',
                $event->getTags(),
            );
        }
    }

    public function testAllTenantCommandKeepsSentryScopeBalanced(): void
    {
        $this->extraConfig = [
            'sentry.dsn' => 'https://public@example.com/1',
            'sentry.breadcrumbs.command_info' => true,
        ];
        $this->refreshApplication();

        $first = (new Tenant)->forceFill(['id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d1', 'status' => TenantStatus::Active]);
        $second = (new Tenant)->forceFill(['id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d2', 'status' => TenantStatus::Active]);
        $builder = Double::for(Builder::class)->strict();
        $builder->expects('lazyById')->returns(LazyCollection::make([$first, $second]));
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('tenantSelection')->with(false)->returns($builder);
        $this->app->instance(TenantRepository::class, $tenants);
        $this->app->forgetInstance(TenancyManager::class);

        $baselineScope = $this->currentScope();

        $outer = new SentryMultiTenantCommand;
        $outer->setHypervel($this->app);
        $this->assertSame(Command::SUCCESS, (new CommandTester($outer))->execute(['--all-tenants' => true]));
        $this->assertSame($baselineScope, $this->currentScope());
    }

    /**
     * Apply all global processors through the current process-static hub.
     */
    protected function applyThroughCurrentHub(Event $event): Event
    {
        $processed = null;

        SentrySdk::getCurrentHub()->configureScope(
            static function (Scope $scope) use (
                $event,
                &$processed,
            ): void {
                $processed = $scope->applyToEvent($event);
            },
        );

        $this->assertInstanceOf(Event::class, $processed);

        return $processed;
    }

    /**
     * Return the active Sentry scope from the current hub.
     */
    protected function currentScope(): Scope
    {
        $current = null;

        SentrySdk::getCurrentHub()->configureScope(static function (Scope $scope) use (&$current): void {
            $current = $scope;
        });

        $this->assertInstanceOf(Scope::class, $current);

        return $current;
    }

    /**
     * Return the tenancy-owned process-lifetime processors.
     *
     * @return list<Closure>
     */
    protected function tenancyProcessors(): array
    {
        $property = new ReflectionProperty(
            Scope::class,
            'globalEventProcessors',
        );

        return array_values(array_filter(
            $property->getValue(),
            static fn (mixed $processor): bool => $processor instanceof Closure
                && (new ReflectionFunction($processor))
                    ->getClosureScopeClass()
                    ?->getName() === TenancyIntegration::class,
        ));
    }
}

#[AsCommand(name: 'sentry:test-all-tenants')]
class SentryMultiTenantCommand extends Command
{
    use TenantAwareCommand;

    protected ?string $signature = 'sentry:test-all-tenants';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
