<?php

declare(strict_types=1);

namespace Hypervel\Sanctum\Console\Commands;

use Hypervel\Console\Command;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Sanctum\Sanctum;
use Symfony\Component\Console\Attribute\AsCommand;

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
        $model = Sanctum::personalAccessTokenModel();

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
        $expiredCount = $this->prune($model::where('expires_at', '<', $now->subHours($hours)));
        $this->info("Pruned {$expiredCount} expired tokens.");

        if ($expiration) {
            $this->info('Pruning tokens with expired expiration value based on configuration file...');

            $configExpiredCount = $this->prune($model::where('created_at', '<', $now->subMinutes($expiration + ($hours * 60))));
            $this->info("Pruned {$configExpiredCount} tokens based on configuration expiration.");
        } else {
            $this->warn('Expiration value not specified in configuration file.');
        }

        $this->info("Tokens expired for more than [{$hours} hours] pruned successfully.");

        return Command::SUCCESS;
    }

    /**
     * Delete expired tokens in batches to limit the time each write holds locks.
     */
    protected function prune(Builder $query): int
    {
        $chunkSize = 1000;
        $query->orderBy($query->getModel()->getQualifiedKeyName())->limit($chunkSize);
        $total = 0;

        do {
            $deleted = $query->delete();
            $total += $deleted;
        } while ($deleted === $chunkSize);

        return $total;
    }
}
