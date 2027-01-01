<?php

declare(strict_types=1);

namespace Hypervel\Cache\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\RedisStore;
use Hypervel\Console\Command;
use Hypervel\Support\Str;

use function array_unique;
use function array_unshift;
use function method_exists;
use function number_format;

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
        $manager = $this->hypervel->make(CacheManager::class);
        $names = $this->argument('additional-stores');
        if (($first = $this->argument('store')) !== null) {
            array_unshift($names, $first);
        }
        $names = $names === [] ? $manager->pruningStoreNames('stale_tags') : array_unique($names);
        if ($names === []) {
            $this->error('No indexed Redis cache stores selected. Name a store or set cache.pruning.stale_tags.stores.');

            return self::FAILURE;
        }

        $stores = [];
        foreach ($names as $root) {
            $supported = false;
            foreach ($manager->pruningStores($root, 'redis') as $name => $store) {
                if ($store instanceof RedisStore ? ! $store->supportsTags() : ! method_exists($store, 'flushStaleTags')) {
                    continue;
                }

                $stores[$name] = $store;
                $supported = true;
            }

            if (! $supported) {
                $this->error("Cache store [{$root}] does not support pruning stale tags.");

                return self::FAILURE;
            }
        }

        foreach ($stores as $name => $store) {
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
