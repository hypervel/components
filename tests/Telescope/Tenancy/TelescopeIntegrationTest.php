<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Tenancy;

use Hypervel\Console\Command;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Support\LazyCollection;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\TelescopeServiceProvider;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Tester\CommandTester;

use function Hypervel\Coroutine\parallel;

class TelescopeIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    private bool $registerTelescopeFirst = false;

    /** @var array<string, mixed> */
    private array $extraConfig = [];

    protected function getPackageProviders(Application $app): array
    {
        return $this->registerTelescopeFirst
            ? [
                TelescopeServiceProvider::class,
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
            ]
            : [
                DomainParserServiceProvider::class,
                TenancyServiceProvider::class,
                TelescopeServiceProvider::class,
            ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'database.default' => 'testing',
            'tenancy.cache.store' => 'array',
            'telescope.enabled' => false,
            'telescope.storage.database.connection' => 'testing',
            'telescope.tenancy.tag_entries' => true,
            ...$this->extraConfig,
        ]);
    }

    private function rebootApplication(): void
    {
        Telescope::flushState();
        $this->refreshApplication();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTagsEntriesFromCurrentAndInheritedTenantFramesInBothProviderOrders(bool $telescopeFirst): void
    {
        $this->registerTelescopeFirst = $telescopeFirst;
        $this->rebootApplication();

        $this->assertCount(1, Telescope::$tagUsing);

        $callback = Telescope::$tagUsing[0];
        $tenancy = $this->app->make(TenancyManager::class);

        $this->assertSame(
            [],
            $callback(
                IncomingEntry::make([])->type(EntryType::REQUEST),
            ),
        );

        $tenant = (new Tenant)->forceFill([
            'id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d9',
            'status' => TenantStatus::Active,
        ]);
        $tenancy->setTenant($tenant);

        $this->assertSame(
            ['tenant:' . $tenant->id],
            $callback(IncomingEntry::make([])->type(EntryType::JOB)),
        );

        [$childTags] = parallel([
            static fn (): array => $callback(
                IncomingEntry::make([])->type(EntryType::REQUEST),
            ),
        ]);

        $this->assertSame(['tenant:' . $tenant->id], $childTags);
    }

    public function testDisablingTaggingSkipsTagCallbackWhileKeepingGlobalMonitoringTables(): void
    {
        $this->extraConfig = ['telescope.tenancy.tag_entries' => false];
        $this->rebootApplication();

        $this->assertSame([], Telescope::$tagUsing);
        $this->assertMonitoringTablesGlobal(true);
    }

    #[TestWith(['testing_migrations', true])]
    #[TestWith(['telemetry', false])]
    public function testGlobalMonitoringTableClassificationTracksTenantAndMigrationConnections(
        string $storageConnection,
        bool $expectedGlobal,
    ): void {
        $this->extraConfig = [
            'database.connections.testing.migrations_connection' => 'testing_migrations',
            'telescope.storage.database.connection' => $storageConnection,
        ];
        $this->rebootApplication();

        $this->assertMonitoringTablesGlobal($expectedGlobal);
    }

    public function testAllTenantAndZeroHandlerNestedCommandsKeepTelescopeRecordingBalanced(): void
    {
        $this->extraConfig = [
            'telescope.enabled' => true,
            'telescope.defer' => false,
        ];
        $this->rebootApplication();

        $stored = 0;
        $repository = Double::for(EntriesRepository::class)->strict();
        $repository->allows('store')->resolves(static function () use (&$stored): void {
            ++$stored;
        });
        $repository->allows('update')->returns(null);
        $this->app->instance(EntriesRepository::class, $repository);

        $first = (new Tenant)->forceFill(['id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d1', 'status' => TenantStatus::Active]);
        $second = (new Tenant)->forceFill(['id' => '019bf7ad-4dbc-7a5c-b971-ea427aa542d2', 'status' => TenantStatus::Active]);
        $builder = Double::for(Builder::class)->strict();
        $builder->expects('lazyById')->returns(LazyCollection::make([$first, $second]));
        $tenants = Double::for(TenantRepository::class)->strict();
        $tenants->expects('tenantSelection')->with(false)->returns($builder);
        $tenants->expects('findByKeyOrSlug')->with('missing')->returns(null);
        $this->app->instance(TenantRepository::class, $tenants);
        $this->app->forgetInstance(TenancyManager::class);

        Telescope::stopRecording();

        $outer = new TelescopeMultiTenantCommand;
        $outer->setHypervel($this->app);
        $this->assertSame(Command::SUCCESS, (new CommandTester($outer))->execute(['--all-tenants' => true]));

        // Both tenant handlers ran under one balanced recording session and flushed on AfterExecute.
        $this->assertFalse(Telescope::isRecording());
        $this->assertSame(1, $stored);

        // A nested command that exits before BeforeHandle (missing tenant) leaves the outer recording active until outer exits.
        $nested = new TelescopeZeroHandlerOuterCommand;
        $nested->setHypervel($this->app);
        $this->assertSame(Command::SUCCESS, (new CommandTester($nested))->execute([]));

        $this->assertTrue($nested->recordingAfterInner);
        $this->assertFalse(Telescope::isRecording());
        $this->assertSame(2, $stored);
    }

    private function assertMonitoringTablesGlobal(bool $expected): void
    {
        $policies = $this->app->make(TenantTablePolicyRegistrar::class);

        $this->assertSame($expected, $policies->declaresGlobal('telescope_entries'));
        $this->assertSame($expected, $policies->declaresGlobal('telescope_entries_tags'));
        $this->assertSame($expected, $policies->declaresGlobal('telescope_monitoring'));
    }
}

#[AsCommand(name: 'telescope:test-all-tenants')]
class TelescopeMultiTenantCommand extends Command
{
    use TenantAwareCommand;

    protected ?string $signature = 'telescope:test-all-tenants';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}

#[AsCommand(name: 'telescope:test-outer-nested')]
class TelescopeZeroHandlerOuterCommand extends Command
{
    protected ?string $signature = 'telescope:test-outer-nested';

    public bool $recordingAfterInner = false;

    public function handle(): int
    {
        $inner = new TelescopeMultiTenantCommand;
        $inner->setHypervel($this->getHypervel());
        (new CommandTester($inner))->execute(['--tenant' => 'missing']);

        $this->recordingAfterInner = Telescope::isRecording();

        return self::SUCCESS;
    }
}
