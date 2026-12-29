<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Console;

use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\ProcessRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProcessInspector;
use Hypervel\Tests\Horizon\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

use function getmypid;

class PurgeCommandTest extends TestCase
{
    use VerifiesDoubles;

    // Signal 0 probes for existence. Signal -1 fails without delivering a signal.
    #[TestWith(['0', 0])]
    #[TestWith(['-1', 1])]
    public function testPurgeReportsSignalFailuresAndForgetsExpiredIdsWithoutSignalingDamagedOnes(string $signal, int $exitCode): void
    {
        $master = MasterSupervisor::basename() . '-test';
        $processId = getmypid();
        $damaged = ['0', '-1', '1; id', ' 2', '+3', '2147483648', '99999999999999999999'];

        $masters = Double::for(MasterSupervisorRepository::class)->strict();
        $masters->expects('names')->returns([$master, MasterSupervisor::basename() . '-2-test']);
        $this->app->instance(MasterSupervisorRepository::class, $masters);

        $supervisors = Double::for(SupervisorRepository::class)->strict();
        $supervisors->expects('longestActiveTimeout')->returns(0);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $inspector = Double::for(ProcessInspector::class)->strict();
        $inspector->expects('orphaned')->returns(['2147483647']);
        $this->app->instance(ProcessInspector::class, $inspector);

        $processes = Double::for(ProcessRepository::class)->strict();
        $processes->expects('orphaned')->with($master, ['2147483647']);
        $processes->expects('orphanedFor')->with($master, 0)->returns([$processId, '2147483647', ...$damaged]);
        $forgotten = [];
        $processes->allows('forgetOrphans')->resolves(function (string $master, array $processIds) use (&$forgotten): void {
            $forgotten[] = $processIds[0];
        });
        $this->app->instance(ProcessRepository::class, $processes);

        $command = $this->artisan('horizon:purge', ['--signal' => $signal])
            ->expectsOutputToContain("Process: {$processId}");

        foreach (['Process: 0', 'Process: -1', '; id', 'Process:  2', 'Process: +3', 'Process: 2147483648', 'Process: 9999'] as $unexpected) {
            $command->doesntExpectOutputToContain($unexpected);
        }

        $command->assertExitCode($exitCode)->run();

        $this->assertSame([$processId, '2147483647', ...$damaged], $forgotten);
    }
}
