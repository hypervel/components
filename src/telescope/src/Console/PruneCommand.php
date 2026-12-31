<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Console;

use Hypervel\Console\Command;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Number;
use Hypervel\Telescope\Contracts\PrunableRepository;

class PruneCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'telescope:prune {--hours=24 : The number of hours to retain Telescope data} {--keep-exceptions : Retain exception data}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune stale entries from the Telescope database';

    /**
     * Execute the console command.
     */
    public function handle(PrunableRepository $repository): void
    {
        $hours = Number::tryParseNonNegativeInteger($this->option('hours'));

        if ($hours === null) {
            $this->fail('The --hours option must be a non-negative integer.');
        }

        $this->info($repository->prune(CarbonImmutable::now()->subHours($hours), $this->option('keep-exceptions')) . ' entries pruned.');
    }
}
