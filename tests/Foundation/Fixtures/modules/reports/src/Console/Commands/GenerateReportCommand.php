<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Console\Commands;

use Hypervel\Console\Command;

class GenerateReportCommand extends Command
{
    protected ?string $signature = 'reports:generate';

    protected string $description = 'Generate a report';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->info('Report generated');
    }
}
