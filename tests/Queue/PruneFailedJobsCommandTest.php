<?php

declare(strict_types=1);

namespace Hypervel\Tests\Queue;

use Hypervel\Queue\Failed\DatabaseUuidFailedJobProvider;
use Hypervel\Queue\Failed\FailedJobProviderInterface;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

class PruneFailedJobsCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testRejectsANegativeRetentionBeforePruning(): void
    {
        $provider = Double::for(DatabaseUuidFailedJobProvider::class)->strict();
        $provider->expects('prune')->never();
        $this->app->instance(FailedJobProviderInterface::class, $provider);

        $this->artisan('queue:prune-failed --hours=-1')
            ->expectsOutputToContain('The --hours option must be a non-negative integer.')
            ->assertFailed();
    }
}
