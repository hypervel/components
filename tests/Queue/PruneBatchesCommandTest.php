<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Bus\BatchRepository;
use Hypervel\Bus\DatabaseBatchRepository;
use Hypervel\Bus\PrunableBatchRepository;
use Hypervel\Queue\Console\PruneBatchesCommand;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class PruneBatchesCommandTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith(['queue:prune-batches --cancelled=typo', 'cancelled'])]
    #[TestWith(['queue:prune-batches --hours', 'hours'])]
    #[TestWith(['queue:prune-batches', 'unfinished', ['--unfinished' => true]])]
    public function testInvalidRetentionFailsBeforePruning(string $command, string $option, array $arguments = []): void
    {
        $repository = Double::for(DatabaseBatchRepository::class)->strict();
        $repository->expects('prune')->never();
        $this->app->instance(BatchRepository::class, $repository);

        $this->artisan($command, $arguments)->expectsOutputToContain("The --{$option} option must be a non-negative integer.")->assertFailed();
    }

    public function testAllowPruningAllUnfinishedBatches(): void
    {
        $now = $this->freezeSecond();
        $repo = Double::for(DatabaseBatchRepository::class)->strict();
        $repo->expects('prune');
        $repo->expects('pruneUnfinished')->with($now);

        $this->app->instance(BatchRepository::class, $repo);

        $command = new PruneBatchesCommand;
        $command->setHypervel($this->app);

        $command->run(new ArrayInput(['--unfinished' => 0]), new NullOutput);
    }

    public function testAllowPruningAllCancelledBatches(): void
    {
        $now = $this->freezeSecond();
        $repo = Double::for(DatabaseBatchRepository::class)->strict();
        $repo->expects('prune');
        $repo->expects('pruneCancelled')->with($now);

        $this->app->instance(BatchRepository::class, $repo);

        $command = new PruneBatchesCommand;
        $command->setHypervel($this->app);

        $command->run(new ArrayInput(['--cancelled' => 0]), new NullOutput);
    }

    public function testCustomPrunableBatchRepositorySupportsUnfinishedAndCancelledPruning(): void
    {
        $now = $this->freezeSecond();
        $repository = Double::for(PrunableBatchRepository::class)->strict();
        $repository->expects('prune')->with($now->subHours(24))->returns(1);
        $repository->expects('pruneUnfinished')->with($now->subHours(72))->returns(2);
        $repository->expects('pruneCancelled')->with($now->subHours(48))->returns(3);

        $this->app->instance(BatchRepository::class, $repository);

        $this->artisan('queue:prune-batches --unfinished=72 --cancelled=48')
            ->expectsOutputToContain('1 entries deleted.')
            ->expectsOutputToContain('2 unfinished entries deleted.')
            ->expectsOutputToContain('3 cancelled entries deleted.')
            ->assertSuccessful();
    }
}
