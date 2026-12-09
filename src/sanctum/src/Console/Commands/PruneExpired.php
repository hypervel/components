<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Query\Grammars\MySqlGrammar;
use Hypervel\Sanctum\Sanctum;
use Symfony\Component\Console\Attribute\AsCommand;

use function filter_var;
use function Hypervel\Support\now;

#[AsCommand(name: 'sanctum:prune-expired')]
class PruneExpired extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'sanctum:prune-expired {--hours=24 : The number of hours to retain expired Sanctum tokens}';

    /**
     * The console command description.
     */
    protected string $description = 'Prune tokens expired for more than specified number of hours';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $hours = filter_var(
            $this->option('hours'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]],
        );

        if ($hours === false) {
            $this->error('The --hours option must be a non-negative integer.');

            return Command::FAILURE;
        }

        $expiration = config()->nullableInteger('sanctum.expiration');

        $this->info('Pruning tokens with expired expires_at timestamps...');

        $now = now();
        $model = Sanctum::personalAccessTokenModel();
        $query = $model::query()->applyScopes()->withoutGlobalScopes();

        $expiredCount = $this->prune((clone $query)->where($query->qualifyColumn('expires_at'), '<', $now->subHours($hours)));
        $this->info("Pruned {$expiredCount} expired tokens.");

        if ($expiration) {
            $this->info('Pruning tokens with expired expiration value based on configuration file...');

            $configExpiredCount = $this->prune($query->where($query->qualifyColumn('created_at'), '<', $now->subMinutes($expiration + ($hours * 60))));
            $this->info("Pruned {$configExpiredCount} tokens based on configuration expiration.");
        } else {
            $this->warn('Expiration value not specified in configuration file.');
        }

        $this->info("Tokens expired for more than [{$hours} hours] pruned successfully.");

        return Command::SUCCESS;
    }

    /**
     * Delete expired tokens in batches to limit the time each write holds locks.
     *
     * @param Builder<*> $query
     */
    protected function prune(Builder $query): int
    {
        $chunkSize = 1000;
        $key = $query->getModel()->getKeyName();
        $qualifiedKey = $query->qualifyColumn($key);
        $base = $query->getQuery()->identifiedBy($key);
        $total = 0;

        // MySQL cannot limit a joined delete. Page the matching keys on the writer instead.
        if ($base->joins && $base->getGrammar() instanceof MySqlGrammar) {
            (clone $base)->reorder()->select($qualifiedKey)->useWritePdo()->chunkById(
                $chunkSize,
                function ($rows) use ($query, $key, $qualifiedKey, &$total): void {
                    $total += (clone $query)->reorder()->whereIn($qualifiedKey, $rows->pluck($key))->delete();
                },
                $qualifiedKey,
                $key,
            );

            return $total;
        }

        $query->orderBy($qualifiedKey)->limit($chunkSize);

        do {
            $deleted = $query->delete();
            $total += $deleted;
        } while ($deleted === $chunkSize || ($base->joins && $deleted > 0));

        return $total;
    }
}
