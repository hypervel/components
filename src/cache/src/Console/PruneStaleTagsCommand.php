<?php

declare(strict_types=1);

namespace Hypervel\Cache\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Cache\Factory as CacheContract;
use Hypervel\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_unique;
use function method_exists;
use function number_format;

#[AsCommand(name: 'cache:prune-stale-tags')]
class PruneStaleTagsCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'cache:prune-stale-tags {store? : The name of the store you would like to prune tags from}
                                {additional-stores?* : Additional stores to prune in order}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune stale cache tags from the cache';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $manager = $this->hypervel->make(CacheContract::class);

        $stores = [];
        foreach (array_unique([$this->argument('store'), ...$this->argument('additional-stores')]) as $name) {
            $stores[$name ?? $this->hypervel->make('config')->string('cache.default')] = $manager->store($name)->getStore();
        }

        foreach ($stores as $name => $store) {
            if (! method_exists($store, 'flushStaleTags')) {
                $this->components->info("Cache store [{$name}] does not support pruning stale tags.");

                continue;
            }

            $stats = $store->flushStaleTags();

            if ($stats) {
                $this->table(
                    ['Metric', 'Value'],
                    collect($stats)->map(fn (int $value, string $key) => [
                        Str::headline($key),
                        number_format($value),
                    ])->values()->all()
                );

                $this->newLine();
            }

            $this->components->info("Stale cache tags pruned from [{$name}].");
        }

        return self::SUCCESS;
    }
}
