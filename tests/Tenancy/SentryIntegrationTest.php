<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Sentry\SentryServiceProvider;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Integrations\Sentry\SentryIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ReflectionFunction;
use ReflectionProperty;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Scope;

use function array_filter;
use function array_values;
use function count;
use function Hypervel\Coroutine\parallel;

class SentryIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            SentryServiceProvider::class,
        ];
    }

    /**
     * Assert repeated initialization keeps one process-lifetime processor.
     */
    public function testRegistersOneProcessLifetimeProcessor(): void
    {
        $this->assertCount(1, $this->tenancyProcessors());

        $integration = $this->app->make(SentryIntegration::class);
        $integration->initialize();
        $integration->initialize();

        $this->assertCount(1, $this->tenancyProcessors());
    }

    /**
     * Assert Sentry reads the current and inherited tenant at capture time.
     */
    public function testTagsEventsFromTheCurrentAndInheritedTenantFrames(): void
    {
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

    /**
     * Assert the convenience kill switch is read when each event is captured.
     */
    public function testDoesNotTagEventsWhenTheIntegrationIsDisabled(): void
    {
        $this->app->make(TenancyManager::class)->setTenant(
            (new Tenant)->forceFill([
                'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
                'status' => TenantStatus::Active,
            ]),
        );
        config()->set('tenancy.integrations.sentry', false);

        $event = $this->applyThroughCurrentHub(Event::createEvent());

        $this->assertArrayNotHasKey('tenant', $event->getTags());
    }

    /**
     * Assert the surviving processor is inert outside a tenancy container.
     */
    public function testSurvivesReplacementContainersWithoutTenancyConfiguration(): void
    {
        $this->assertCount(1, $this->tenancyProcessors());

        $unbound = new Container;
        $configured = new Container;
        $configured->instance('config', new Repository);

        foreach ([$unbound, $configured] as $replacement) {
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

    /**
     * Assert an unloaded provider does not register a processor.
     */
    public function testDoesNotRegisterWithoutTheSentryProvider(): void
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->expects('providerIsLoaded')
            ->with(SentryServiceProvider::class)
            ->returns(false);
        $before = count($this->tenancyProcessors());

        (new UnloadedSentryIntegration($app->instance()))->initialize();

        $this->assertCount($before, $this->tenancyProcessors());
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
                    ?->getName() === SentryIntegration::class,
        ));
    }
}

class UnloadedSentryIntegration extends SentryIntegration
{
    protected static bool $processorRegistered = false;
}
