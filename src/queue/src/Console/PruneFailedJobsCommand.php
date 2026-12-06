<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\Command;
use Hypervel\Queue\Failed\FailedJobProviderInterface;
use Hypervel\Queue\Failed\PrunableFailedJobProvider;
use Hypervel\Support\CarbonImmutable;
use Symfony\Component\Console\Attribute\AsCommand;

use function filter_var;

#[AsCommand(name: 'queue:prune-failed')]
class PruneFailedJobsCommand extends Command
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'queue:prune-failed
                {--hours=24 : The number of hours to retain failed jobs data}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune stale entries from the failed jobs table';

    /**
     * Execute the console command.
     */
    public function handle(): ?int
    {
        $hours = filter_var($this->option('hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($hours === false) {
            $this->fail('The --hours option must be a non-negative integer.');
        }

        $failer = $this->hypervel->make(FailedJobProviderInterface::class);

        if ($failer instanceof PrunableFailedJobProvider) {
            $count = $failer->prune(CarbonImmutable::now()->subHours($hours));
        } else {
            $this->components->error('The [' . class_basename($failer) . '] failed job storage driver does not support pruning.');

            return self::FAILURE;
        }

        $this->components->info("{$count} entries deleted.");

        return null;
    }
}
