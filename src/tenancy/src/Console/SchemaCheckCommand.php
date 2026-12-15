<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tenancy:schema:check')]
class SchemaCheckCommand extends Command
{
    /**
     * The console command description.
     */
    protected string $description
        = 'Check tenancy schema and data-operation configuration';

    /**
     * Create the tenancy schema check command.
     */
    public function __construct(
        protected DataOperationPreflight $preflight,
        protected Repository $config,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $exportDiskConfigured = $this->config->nullableString('tenancy.export.disk') !== null;

        if ($exportDiskConfigured) {
            $this->preflight->validateForExport();
        } else {
            $this->preflight->validate();
        }

        $this->preflight->validateExternalStateCleaners();

        if ($exportDiskConfigured) {
            $name = $this->preflight->exportDiskName();

            $this->preflight->exportDisk($name);
            $this->preflight->exportCommitId();
        }

        $this->components->info(
            'The tenancy schema and data-operation configuration are valid.',
        );

        return self::SUCCESS;
    }
}
