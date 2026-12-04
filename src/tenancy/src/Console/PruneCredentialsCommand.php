<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Models\ImpersonationToken;
use Hypervel\Tenancy\Models\SessionHandoffToken;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenancy:prune-credentials')]
class PruneCredentialsCommand extends Command
{
    protected ?string $signature = 'tenancy:prune-credentials {--pretend : Count the eligible credentials without deleting them}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune session handoff and impersonation tokens across tenants';

    /**
     * Prune credentials from central context, including tables protected by row-level security.
     */
    public function handle(TenancyManager $tenancy): int
    {
        if ($tenancy->hasTenant()) {
            $this->components->error('Run tenancy:prune-credentials outside a tenant context.');

            return self::FAILURE;
        }

        return $tenancy->withoutTenantScope(fn (): int => $this->call('model:prune', [
            '--model' => [SessionHandoffToken::class, ImpersonationToken::class],
            '--pretend' => $this->option('pretend'),
        ]));
    }
}
