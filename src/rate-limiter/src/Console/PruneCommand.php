<?php

declare(strict_types=1);

namespace Hypervel\RateLimiter\Console;

use Hypervel\Console\Command;
use Hypervel\RateLimiter\Contracts\PrunableStore;
use Hypervel\RateLimiter\RateLimiter;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_unique;

#[AsCommand(name: 'rate-limiter:prune')]
class PruneCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'rate-limiter:prune
                                {store? : The rate limiter store to prune}
                                {additional-stores?* : Additional stores to prune in order}
                                {--chunk=1000 : The number of expired entries to delete per batch}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune expired rate limiter state';

    /**
     * Execute the console command.
     */
    public function handle(RateLimiter $rateLimiter): int
    {
        $stores = [];

        foreach (array_unique([$this->argument('store'), ...$this->argument('additional-stores')]) as $name) {
            $name ??= $rateLimiter->getDefaultInstance();
            $store = $rateLimiter->store($name)->getStore();

            if (! $store instanceof PrunableStore) {
                $this->components->error("Rate limiter store [{$name}] does not support pruning.");

                return self::FAILURE;
            }

            $stores[] = $store;
        }

        $pruned = 0;
        $chunk = (int) $this->option('chunk');

        foreach ($stores as $store) {
            $pruned += $store->pruneExpired($chunk);
        }

        $this->components->info("Pruned {$pruned} expired rate limiter entries.");

        return self::SUCCESS;
    }
}
