<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Tenancy\Actions\ImportTenant;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenants:import')]
class ImportTenantCommand extends Command
{
    protected ?string $signature = 'tenants:import {path : The relative archive prefix}';

    /**
     * The console command description.
     */
    protected string $description = 'Import a tenant archive';

    /**
     * Create the tenant import command.
     */
    public function __construct(
        protected ImportTenant $import,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $operationUuid = $this->import->handle(
            (string) $this->argument('path'),
        );
        $this->components->info(
            "Started tenant import operation [{$operationUuid}].",
        );

        return self::SUCCESS;
    }
}
