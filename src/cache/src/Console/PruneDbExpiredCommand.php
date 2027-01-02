<?php

declare(strict_types=1);

namespace Hypervel\Cache\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Cache\DatabaseStore;
use Hypervel\Console\Command;
use Symfony\Component\Console\Input\InputArgument;

use function array_unique;
use function array_unshift;

class PruneDbExpiredCommand extends Command
{
    /**
     * The console command name.
     */
    protected ?string $name = 'cache:prune-db-expired';

    /**
     * The console command description.
     */
    protected string $description = 'Prune expired cache entries from the database cache';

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
        $names = $names === [] ? $manager->pruningStoreNames('database') : array_unique($names);
        if ($names === []) {
            $this->error('No database cache stores selected. Name a store or set cache.pruning.database.stores.');

            return self::FAILURE;
        }

        $targets = [];
        foreach ($names as $root) {
            $supported = false;
            foreach ($manager->pruningStores($root, 'database') as $name => $store) {
                if ($store instanceof DatabaseStore) {
                    $targets[$name] = $store;
                    $supported = true;
                }
            }

            if (! $supported) {
                $this->error("Cache store [{$root}] has no database store to prune.");

                return self::FAILURE;
            }
        }

        $deleted = 0;

        foreach ($targets as $target) {
            $deleted += $target->pruneExpired();
        }

        $this->info("Successfully pruned {$deleted} expired cache entries.");

        return self::SUCCESS;
    }

    /**
     * Get the console command arguments.
     */
    protected function getArguments(): array
    {
        return [
            ['store', InputArgument::OPTIONAL, 'The name of the store you would like to prune'],
            ['additional-stores', InputArgument::IS_ARRAY, 'Additional stores to prune in order'],
        ];
    }
}
