<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Database\Rls\RlsManager;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenancy:rls')]
class RlsCommand extends Command
{
    /**
     * The console command description.
     */
    protected string $description
        = 'Apply and verify PostgreSQL tenant row-level security';

    /**
     * Create the PostgreSQL row-level security command.
     */
    public function __construct(
        protected RlsManager $rls,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        foreach ($this->rls->reconcile() as $warning) {
            $this->components->warn($warning);
        }

        $this->components->info(
            'PostgreSQL tenant row-level security is configured.',
        );
        $this->components->info(
            'Use a direct database connection or a connection pooler in session-pooling mode; transaction and statement pooling are not supported.',
        );

        return self::SUCCESS;
    }
}
