<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Concerns;

use Hypervel\Console\Command;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Tenancy\Contracts\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantRepository;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function count;
use function is_string;
use function trim;

/**
 * @phpstan-require-extends Command
 */
trait TenantAwareCommand
{
    /**
     * Configure tenant selection.
     */
    protected function configure(): void
    {
        parent::configure();

        $this->addOption(
            'tenant',
            null,
            InputOption::VALUE_REQUIRED,
            'Run the command for the tenant with this key or slug',
        );
        $this->addOption(
            'all-tenants',
            null,
            InputOption::VALUE_NONE,
            'Run the command for every customer tenant',
        );
    }

    /**
     * Execute the command in tenant context.
     */
    protected function executeCommand(InputInterface $input, OutputInterface $output): int
    {
        $identifier = $input->getOption('tenant');
        $allTenants = $input->getOption('all-tenants') === true;

        if (($identifier !== null) === $allTenants) {
            $this->components->error('Specify exactly one of --tenant or --all-tenants.');

            return self::FAILURE;
        }

        $tenancy = $this->getHypervel()->make(TenancyManager::class);

        if ($allTenants) {
            return $this->executeForAllTenants($tenancy, $input, $output);
        }

        if (! is_string($identifier) || trim($identifier) === '') {
            $this->components->error('The --tenant option must contain a tenant key or slug.');

            return self::FAILURE;
        }

        $repository = $this->getHypervel()->make(TenantRepository::class);
        $tenant = $repository->findByKeyOrSlug($identifier);

        if ($tenant === null) {
            $this->components->error("Tenant [{$identifier}] was not found.");

            return self::FAILURE;
        }

        return $tenancy->forTenant(
            $tenant,
            fn (): int => $this->executeForTenant($input, $output),
        );
    }

    /**
     * Execute the command for every customer tenant.
     */
    protected function executeForAllTenants(
        TenancyManager $tenancy,
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $failedStatuses = [];
        $result = $tenancy->runForEach(
            null,
            function (Tenant $tenant) use (
                $input,
                $output,
                &$failedStatuses,
            ): void {
                $status = $this->executeForTenant($input, $output);

                if ($status !== self::SUCCESS) {
                    $failedStatuses[$tenant->getTenantKey()] = $status;
                }
            },
        );

        foreach ($failedStatuses as $tenantKey => $status) {
            $this->components->error(
                "Tenant [{$tenantKey}] exited with status [{$status}].",
            );
        }

        foreach ($result->failures as $tenantKey => $throwable) {
            $this->components->error(
                "Tenant [{$tenantKey}] failed: {$throwable->getMessage()}",
            );
        }

        $failed = count($failedStatuses) + count($result->failures);
        $succeeded = $result->attempted - $failed;
        $this->components->info(
            "Processed {$result->attempted} tenants: {$succeeded} succeeded, {$failed} failed.",
        );

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Execute one tenant invocation through the framework command lifecycle.
     */
    protected function executeForTenant(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        // A void handler leaves the framework exit code unchanged, so do not
        // carry a previous tenant's status into this handler lifecycle.
        $this->exitCode = self::SUCCESS;

        $callbacks = $this->getHypervel()->make(DeferredCallbackCollection::class);

        return $callbacks->withScope(function () use ($callbacks, $input, $output): int {
            try {
                $status = parent::executeCommand($input, $output);
            } catch (Throwable $exception) {
                if (! Coroutine::causedByCancellation($exception)) {
                    try {
                        $callbacks->invokeWhen(static fn (DeferredCallback $callback): bool => $callback->always);
                    } catch (Throwable $cleanupFailure) {
                        throw Coroutine::preferCancellation($exception, $cleanupFailure);
                    }
                }

                throw $exception;
            }

            $callbacks->invokeWhen(static fn (DeferredCallback $callback): bool => $status === self::SUCCESS || $callback->always);

            return $status;
        });
    }
}
