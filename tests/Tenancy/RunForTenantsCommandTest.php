<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Console\Application;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\Console\RunForTenantsCommand;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

class RunForTenantsCommandTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('commandRunners')]
    public function testRunsACompleteCommandLineForTheSelectedTenant(bool $registered): void
    {
        $repository = Double::for(TenantRepository::class)->strict();
        $manager = new TenancyManager(
            $repository,
            Double::for(Repository::class)->strict(),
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
        $kernel = Double::for(Kernel::class)->strict();
        $kernel->expects('handle')
            ->resolves(function (
                InputInterface $input,
                OutputInterface $output,
            ) use ($manager, $target): int {
                $this->assertSame('cache:clear', $input->getFirstArgument());
                $this->assertSame(
                    'tenant',
                    $input->getParameterOption('--store'),
                );
                $this->assertSame($target, $manager->tenant());

                return 9;
            });
        $this->app->instance(TenancyManager::class, $manager);
        $this->app->instance(TenantRepository::class, $repository);
        $this->app->instance(Kernel::class, $kernel);
        $command = new RunForTenantsCommand;

        if ($registered) {
            $application = new Application(
                $this->app,
                $this->app->make(Dispatcher::class),
                $this->app->version(),
            );
            $application->addCommand($command);
            $status = $application->run(
                new StringInput('tenants:run "cache:clear --store=tenant" --tenant=acme'),
                new BufferedOutput,
            );
        } else {
            $command->setHypervel($this->app);
            $status = (new CommandTester($command))->execute([
                'command_line' => 'cache:clear --store=tenant',
                '--tenant' => 'acme',
            ]);
        }

        $this->assertSame(9, $status);
        $this->assertSame($caller, $manager->tenant());
    }

    /**
     * Supply application and standalone command execution.
     */
    public static function commandRunners(): iterable
    {
        yield 'registered application' => [true];
        yield 'standalone tester' => [false];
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
