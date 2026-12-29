<?php

declare(strict_types=1);

namespace Hypervel\Scout\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Console\Traits\ResolvesImportChunkSize;
use Hypervel\Scout\Console\Traits\ResolvesScoutModelClass;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Scout;

/**
 * Import model records into the search index.
 */
class ImportCommand extends Command
{
    use ResolvesImportChunkSize;
    use ResolvesScoutModelClass;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'scout:import
        {model : Class name of model to bulk import}
        {--fresh : Flush the index before importing}
        {--c|chunk= : The number of records to import at a time (Defaults to configuration value: `scout.chunk.searchable`)}';

    /**
     * The console command description.
     */
    protected string $description = 'Import the given model into the search index';

    /**
     * Execute the console command.
     *
     * @throws ScoutException
     */
    public function handle(Repository $config): int
    {
        $chunk = $this->resolveImportChunkSize($config);
        if ($chunk === false) {
            return Command::FAILURE;
        }

        Scout::whileImporting(function () use ($chunk): void {
            $class = $this->resolveModelClass((string) $this->argument('model'));
            $fresh = $this->option('fresh');
            $scanned = 0;

            Scout::whileReportingImportProgress(
                function (Collection $models) use ($class, &$scanned): void {
                    $scanned += $models->count();
                    /** @var null|(Model&SearchableInterface) $lastModel */
                    $lastModel = $models->last();
                    $key = $lastModel?->getScoutKey();

                    if ($key !== null) {
                        $this->line("<comment>Scanned [{$class}] models up to ID:</comment> {$key}");
                    }
                },
                function () use ($class, $chunk, $fresh): void {
                    try {
                        if ($fresh) {
                            $class::removeAllFromSearch();
                            $this->info("Requested a flush for [{$class}].");
                        }

                        $class::makeAllSearchable($chunk);
                    } finally {
                        $class::waitForSearchableJobs();
                    }
                }
            );

            $this->info($scanned === 0
                ? "No records found for [{$class}]."
                : "Finished processing [{$class}] for import. Records scanned: {$scanned}.");
        });

        return Command::SUCCESS;
    }
}
