<?php

declare(strict_types=1);

namespace Hypervel\Cache\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Cache\Repository;

use function explode;
use function in_array;
use function is_string;

class ClearCommand extends Command
{
    use Prohibitable;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'cache:clear
                    {store? : The name of the store you would like to clear}
                    {--tags= : The cache tags you would like to clear}
                    {--locks : Only clear cache locks}';

    /**
     * The console command description.
     */
    protected string $description = 'Flush the application cache';

    public function __construct(protected CacheManager $cache)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        if ($this->option('locks')) {
            return $this->clearLocks();
        }

        if (! $this->cache()->flush()) {
            $this->components->error('Failed to clear cache. Make sure you have the appropriate permissions.');

            return self::FAILURE;
        }

        $this->components->info('Application cache cleared successfully.');

        return self::SUCCESS;
    }

    /**
     * Clear all locks from the cache store.
     */
    protected function clearLocks(): int
    {
        $cache = $this->cache();

        if (! $cache->supportsFlushingLocks()) {
            $this->components->error('This cache store does not support clearing locks.');

            return self::FAILURE;
        }

        if (! $cache->flushLocks()) {
            $this->components->error('Failed to clear cache locks. Make sure you have the appropriate permissions.');

            return self::FAILURE;
        }

        $this->components->info('Application cache locks cleared successfully.');

        return self::SUCCESS;
    }

    /**
     * Get the cache instance for the command.
     */
    protected function cache(): Repository
    {
        $tags = $this->tags();
        $cache = $this->cache->store($this->argument('store'));

        return $tags === [] ? $cache : $cache->tags($tags);
    }

    /** @return list<string> */
    protected function tags(): array
    {
        $value = $this->option('tags');
        if ($value === null && ! $this->input->hasParameterOption('--tags', true)) {
            return [];
        }

        if ($this->option('locks')) {
            $this->fail('Cache tags cannot be used when clearing locks.');
        }

        $tags = is_string($value) ? explode(',', $value) : [];
        if ($tags === [] || in_array('', $tags, true)) {
            $this->fail('The --tags option requires a comma-separated list of non-empty tag names.');
        }

        return $tags;
    }
}
