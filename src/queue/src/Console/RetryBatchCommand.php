<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Bus\BatchRepository;
use Hypervel\Console\Command;
use Hypervel\Contracts\Console\Isolatable;
use Symfony\Component\Console\Attribute\AsCommand;

use function array_filter;
use function array_unique;
use function array_values;
use function count;
use function implode;

#[AsCommand(name: 'queue:retry-batch')]
class RetryBatchCommand extends Command implements Isolatable
{
    /**
     * The console command signature.
     */
    protected ?string $signature = 'queue:retry-batch
                            {id?* : The ID of the batch whose failed jobs should be retried}';

    /**
     * The console command description.
     */
    protected string $description = 'Retry the failed jobs for a batch';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $batchesFound = count($ids = $this->getBatchJobIds()) > 0;

        if ($batchesFound) {
            $this->components->info('Pushing failed batch jobs back onto the queue.');
        }

        $exitCode = self::SUCCESS;

        foreach ($ids as $batchId) {
            $batch = $this->hypervel->make(BatchRepository::class)->find($batchId);

            if (! $batch) {
                $this->components->error("Unable to find a batch with ID [{$batchId}].");

                $exitCode = self::FAILURE;

                continue;
            }

            if (empty($batch->failedJobIds)) {
                $this->components->error("The batch with ID [{$batchId}] does not contain any failed jobs.");

                $exitCode = self::FAILURE;

                continue;
            }

            $this->components->info("Pushing failed queue jobs of the batch [{$batchId}] back onto the queue.");

            foreach ($batch->failedJobIds as $failedJobId) {
                $this->components->task(
                    $failedJobId,
                    fn () => $this->callSilent('queue:retry', ['id' => $failedJobId]) === 0
                );
            }

            $this->newLine();
        }

        return $exitCode;
    }

    /**
     * Get the custom mutex name for an isolated command.
     */
    public function isolatableId(): string
    {
        return implode(',', $this->getBatchJobIds());
    }

    /**
     * Get the batch IDs to be retried.
     *
     * @return list<string>
     */
    protected function getBatchJobIds(): array
    {
        $ids = (array) $this->argument('id');

        // Nonempty IDs, including "0", must reach the repository for a result or not-found message.
        return array_values(array_filter(array_unique($ids), static fn (int|string $id): bool => $id !== ''));
    }
}
