<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Console;

use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Tests\Horizon\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

class ProcessSignalCommandsTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Cast to an integer, this ID is out of range, so a missing check fails the test without signaling a real process.
     */
    private const string DAMAGED_PROCESS_ID = '99999999999999999999';

    #[TestWith(['horizon:terminate', 'No processes to terminate.'])]
    #[TestWith(['horizon:pause', 'No processes to pause.'])]
    #[TestWith(['horizon:continue', 'No processes to continue.'])]
    public function testAStoredMasterProcessIdThatIsNotAProcessIdIsNotSignaled(string $command, string $message): void
    {
        $masters = Double::for(MasterSupervisorRepository::class)->strict();
        $masters->expects('all')->returns([
            (object) ['name' => MasterSupervisor::basename() . '-test', 'pid' => self::DAMAGED_PROCESS_ID],
        ]);
        $this->app->instance(MasterSupervisorRepository::class, $masters);

        $this->artisan($command)
            ->expectsOutputToContain($message)
            ->doesntExpectOutputToContain('Process:')
            ->assertExitCode(0);
    }

    #[TestWith(['horizon:pause-supervisor'])]
    #[TestWith(['horizon:continue-supervisor'])]
    public function testAStoredSupervisorProcessIdThatIsNotAProcessIdIsNotSignaled(string $command): void
    {
        $supervisors = Double::for(SupervisorRepository::class)->strict();
        $supervisors->expects('all')->returns([
            (object) ['name' => MasterSupervisor::basename() . '-test:supervisor-1', 'pid' => self::DAMAGED_PROCESS_ID],
        ]);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $this->artisan($command, ['name' => 'supervisor-1'])
            ->expectsOutputToContain('Failed to find a supervisor with this name')
            ->assertExitCode(1);
    }
}
