<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Console\Application;
use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Container\Container as ContainerContract;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Prompts\Prompt;
use Hypervel\Tenancy\Console\RunForTenantsCommand;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantBatchResult;
use Hypervel\Tenancy\TenantRepository;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function ucfirst;

class RunForTenantsCommandTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('invocationModes')]
    public function testForwardsTokensVerbatimForTheSelectedTenant(string $mode): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = new TenancyManager(
            $repository,
            Double::for(Repository::class)->strict(),
            new Container,
        );
        $caller = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781511',
            'caller',
        );
        $target = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781512',
            'acme',
        );
        $manager->setTenant($caller);
        $repository->expects('findByKeyOrSlug')
            ->with('acme')
            ->returns($target);
        $kernel = $this->app->make(Kernel::class);
        $observed = [];
        $kernel->command('tenancy:test-input {model} {phrase} {literal} {--flag=}', function () use ($manager, &$observed): int {
            $observed = [
                $manager->tenantKey(),
                $this->input->isInteractive(),
                $this->argument('model'),
                $this->argument('phrase'),
                $this->argument('literal'),
                $this->option('flag'),
            ];

            return 9;
        });
        $startedAt = $kernel->commandStartedAt();
        $this->app->instance(TenancyManager::class, $manager);
        $this->app->instance(TenantRepository::class, $repository);

        $tokens = ['tenancy:test-input', 'App\Models\Deploy', 'two words', '--flag=yes', '--', '-literal'];
        $command = new RunForTenantsCommand;

        if ($mode === 'argv') {
            $application = new Application(
                $this->app,
                $this->app->make(Dispatcher::class),
                $this->app->version(),
            );
            $application->addCommand($command);
            $status = $application->run(
                new ArgvInput(['artisan', 'tenants:run', '--tenant=acme', '--no-interaction', '--', ...$tokens]),
                new BufferedOutput,
            );
        } elseif ($mode === 'artisan-array') {
            $status = $kernel->call('tenants:run', [
                'artisan_command' => $tokens,
                '--tenant' => 'acme',
                '--no-interaction' => true,
            ], new BufferedOutput);
        } elseif ($mode === 'artisan-string') {
            $status = $kernel->call(
                'tenants:run --tenant=acme --no-interaction -- tenancy:test-input "App\\\Models\\\Deploy" "two words" --flag=yes -- -literal',
                [],
                new BufferedOutput,
            );
        } else {
            $command->setHypervel($this->app);
            $status = (new CommandTester($command))->execute([
                'artisan_command' => $tokens,
                '--tenant' => 'acme',
            ], ['interactive' => false]);
        }

        $this->assertSame(9, $status);
        $this->assertSame(
            [$target->getTenantKey(), false, 'App\Models\Deploy', 'two words', '-literal', 'yes'],
            $observed,
        );
        $this->assertSame($startedAt, $kernel->commandStartedAt());
        $this->assertSame($caller, $manager->tenant());
    }

    /**
     * Supply CLI, programmatic Artisan, and standalone command invocations.
     *
     * @return iterable<string, array{string}>
     */
    public static function invocationModes(): iterable
    {
        yield 'argv after double dash' => ['argv'];
        yield 'programmatic Artisan array' => ['artisan-array'];
        yield 'programmatic Artisan string' => ['artisan-string'];
        yield 'standalone tester' => ['tester'];
    }

    public function testPreservesInteractivityUnlessDisabledByOuterOrNestedFlags(): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = new TenancyManager(
            $repository,
            Double::for(Repository::class)->strict(),
            new Container,
        );
        $target = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781512',
            'acme',
        );
        $repository->allows('findByKeyOrSlug')->with('acme')->returns($target);
        $kernel = $this->app->make(Kernel::class);
        $interactive = [];
        $kernel->command('tenancy:test-interactive', function () use (&$interactive): int {
            $interactive[] = $this->input->isInteractive();

            return 0;
        });
        $this->app->instance(TenancyManager::class, $manager);
        $this->app->instance(TenantRepository::class, $repository);

        $application = new Application(
            $this->app,
            $this->app->make(Dispatcher::class),
            $this->app->version(),
        );
        $application->addCommand(new RunForTenantsCommand);

        $this->assertSame(0, $application->run(
            new ArgvInput(['artisan', 'tenants:run', '--tenant=acme', '--', 'tenancy:test-interactive']),
            new BufferedOutput,
        ));
        $this->assertSame(0, $application->run(
            new ArgvInput(['artisan', 'tenants:run', '--tenant=acme', '--', 'tenancy:test-interactive', '--no-interaction']),
            new BufferedOutput,
        ));
        $this->assertSame(0, $application->run(
            new ArgvInput(['artisan', 'tenants:run', '--tenant=acme', '--no-interaction', '--', 'tenancy:test-interactive']),
            new BufferedOutput,
        ));

        $this->assertSame([true, false, false], $interactive);
    }

    public function testRestoresOutputVerbosityDecorationAndPromptsAcrossAllTenants(): void
    {
        $first = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781521', 'acme');
        $second = $this->tenant('018f89b4-8c37-7af8-a207-cc7ca9781522', 'beta');
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = new class($repository, Double::for(Repository::class)->strict(), $this->app, [$first, $second]) extends TenancyManager {
            /**
             * @param list<Model&TenantContract> $batchTenants
             */
            public function __construct(
                TenantRepository $repository,
                Repository $config,
                ContainerContract $app,
                private array $batchTenants,
            ) {
                parent::__construct($repository, $config, $app);
            }

            public function runForEach(Builder|iterable|null $tenants, Closure $callback, bool $includeLandlord = false): TenantBatchResult
            {
                return parent::runForEach($this->batchTenants, $callback, $includeLandlord);
            }
        };

        $kernel = $this->app->make(Kernel::class);
        $seen = [];
        $kernel->command('tenancy:test-quiet', function () use ($manager, &$seen): int {
            Prompt::fallbackWhen(true);
            $seen[] = [
                'tenant' => $manager->tenantKey(),
                'verbosity' => $this->output->getVerbosity(),
                'decorated' => $this->output->isDecorated(),
                'fallback' => Prompt::shouldFallback(),
            ];

            return 0;
        });
        $this->app->instance(TenancyManager::class, $manager);
        $this->app->instance(TenantRepository::class, $repository);

        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        Prompt::fallbackUsing(static fn (): mixed => null);
        Prompt::fallbackWhen(false);
        $this->assertFalse(Prompt::shouldFallback());

        $application = new Application(
            $this->app,
            $this->app->make(Dispatcher::class),
            $this->app->version(),
        );
        $application->addCommand(new RunForTenantsCommand);

        $status = $application->run(
            new ArgvInput(['artisan', 'tenants:run', '--all-tenants', '--', 'tenancy:test-quiet', '-q', '--no-ansi']),
            $output,
        );

        $this->assertSame(0, $status);
        $this->assertSame([
            [
                'tenant' => $first->getTenantKey(),
                'verbosity' => OutputInterface::VERBOSITY_QUIET,
                'decorated' => false,
                'fallback' => true,
            ],
            [
                'tenant' => $second->getTenantKey(),
                'verbosity' => OutputInterface::VERBOSITY_QUIET,
                'decorated' => false,
                'fallback' => true,
            ],
        ], $seen);
        $this->assertSame(OutputInterface::VERBOSITY_NORMAL, $output->getVerbosity());
        $this->assertTrue($output->isDecorated());
        $this->assertFalse(Prompt::shouldFallback());
        $this->assertStringContainsString('Processed 2 tenants: 2 succeeded, 0 failed.', $output->fetch());
    }

    /**
     * Create a hydrated tenant fixture.
     */
    protected function tenant(string $id, string $slug): TenantContract&Model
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
