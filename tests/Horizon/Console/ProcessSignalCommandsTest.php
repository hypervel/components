<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Console;

use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProcessId;
use Hypervel\Queue\Queue;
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

    public function testStoredProcessIdsMustIdentifyOneProcess(): void
    {
        $this->assertSame(42, ProcessId::parse('42'));

        foreach (['0', '-1', '1; id', ' 2', '+3', '2147483648', self::DAMAGED_PROCESS_ID, true] as $invalid) {
            $this->assertNull(ProcessId::parse($invalid));
        }
    }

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
            ->assertOutputContains($message)
            ->assertOutputMissing('Process:')
            ->assertExitCode(0);
    }

    public function testStatusMatchesTheExactHostAndSupervisorName(): void
    {
        $host = MasterSupervisor::basename();
        $supervisors = Double::for(SupervisorRepository::class)->strict();
        $supervisors->expects('all')->returns([
            (object) ['name' => "{$host}-2-test:mail", 'status' => 'paused'],
            (object) ['name' => "{$host}-test:priority-mail", 'status' => 'paused'],
            (object) ['name' => "{$host}-test:mail", 'status' => 'running'],
        ]);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $this->artisan('horizon:supervisor-status', ['name' => 'mail'])
            ->assertOutputContains('mail is running')
            ->assertExitCode(0);
    }

    #[TestWith([[], SIGTERM])]
    #[TestWith([['--wait' => true], SIGQUIT])]
    public function testFailedTerminationStillSignalsRemainingLocalMastersAndRestartsWorkers(array $options, int $signal): void
    {
        $host = MasterSupervisor::basename();
        $masters = Double::for(MasterSupervisorRepository::class)->strict();
        $masters->expects('all')->returns([
            (object) ['name' => "{$host}-2-test", 'pid' => 2147483645],
            (object) ['name' => "{$host}-abcd", 'pid' => 2147483646],
            (object) ['name' => "{$host}-efgh", 'pid' => 2147483647],
        ]);
        $this->app->instance(MasterSupervisorRepository::class, $masters);

        $this->artisan('horizon:terminate', $options)
            ->assertOutputContains('Sending signal ' . $signal)
            ->assertOutputMissing('2147483645')
            ->assertOutputContains('FAIL')
            ->assertOutputContains('2147483646')
            ->assertOutputContains('2147483647')
            ->assertExitCode(1);

        $this->assertIsInt($this->app->make('cache')->coordinationStore()->get(Queue::protocol()->restartSignalKey));
    }

    #[TestWith(['horizon:pause-supervisor'])]
    #[TestWith(['horizon:continue-supervisor'])]
    public function testFailedSignalToTheExactSupervisorFailsTheCommand(string $command): void
    {
        $host = MasterSupervisor::basename();
        $supervisors = Double::for(SupervisorRepository::class)->strict();
        $supervisors->expects('all')->returns([
            (object) ['name' => "{$host}-2-test:mail", 'pid' => 2147483645],
            (object) ['name' => "{$host}-test:priority-mail", 'pid' => 2147483646],
            (object) ['name' => "{$host}-test:mail", 'pid' => 2147483647],
        ]);
        $this->app->instance(SupervisorRepository::class, $supervisors);

        $this->artisan($command, ['name' => 'mail'])
            ->assertOutputContains('2147483647')
            ->assertExitCode(1);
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
            ->assertOutputContains('Failed to find a supervisor with this name')
            ->assertExitCode(1);
    }
}
