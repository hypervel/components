<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\PrunableBatchRepository;
use Hypervel\Console\Command;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Number;

class PruneBatchesCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'queue:prune-batches
                {--hours=24 : The number of hours to retain batch data}
                {--unfinished= : The number of hours to retain unfinished batch data }
                {--cancelled= : The number of hours to retain cancelled batch data }';

    /**
     * The console command description.
     */
    protected string $description = 'Prune stale entries from the batches database';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $ages = [];

        foreach (['hours', 'unfinished', 'cancelled'] as $option) {
            $value = $this->option($option);
            if ($value === null && $option !== 'hours' && ! $this->input->hasParameterOption("--{$option}")) {
                continue;
            }

            $hours = Number::tryParseNonNegativeInteger($value);
            if ($hours === null) {
                $this->fail("The --{$option} option must be a non-negative integer.");
            }

            $ages[$option] = $hours;
        }

        $repository = $this->hypervel->make(BatchRepository::class);
        $now = CarbonImmutable::now();

        $count = 0;

        if ($repository instanceof PrunableBatchRepository) {
            $count = $repository->prune($now->subHours($ages['hours']));
        }

        $this->components->info("{$count} entries deleted.");

        if (isset($ages['unfinished'])) {
            $count = 0;

            if ($repository instanceof PrunableBatchRepository) {
                $count = $repository->pruneUnfinished($now->subHours($ages['unfinished']));
            }

            $this->components->info("{$count} unfinished entries deleted.");
        }

        if (isset($ages['cancelled'])) {
            $count = 0;

            if ($repository instanceof PrunableBatchRepository) {
                $count = $repository->pruneCancelled($now->subHours($ages['cancelled']));
            }

            $this->components->info("{$count} cancelled entries deleted.");
        }
    }
}
