<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Hypervel\Horizon\SupervisorCommandString;
use Hypervel\Horizon\SupervisorOptions;
use Hypervel\Horizon\WorkerCommandString;
use Hypervel\Support\ProcessUtils;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use Symfony\Component\Process\Process;

use function array_slice;
use function json_decode;

class SupervisorOptionsTest extends IntegrationTestCase
{
    public function testDefaultQueueIsUsedWhenNullIsGiven(): void
    {
        $options = new SupervisorOptions('name', 'redis');
        $this->assertSame('default', $options->queue);
    }

    public function testDefaultQueueIsUsedWhenEmptyStringIsGiven(): void
    {
        $options = new SupervisorOptions('name', 'redis', queue: '');

        $this->assertSame('default', $options->queue);
    }

    public function testZeroQueueIsPreserved(): void
    {
        $options = new SupervisorOptions('name', 'redis', queue: '0');

        $this->assertSame('0', $options->queue);
    }

    public function testOnlySupportedStringStrategiesEnableBalancing(): void
    {
        $this->assertTrue((new SupervisorOptions('name', 'redis', balance: 'simple'))->balancing());
        $this->assertTrue((new SupervisorOptions('name', 'redis', balance: 'auto'))->balancing());
        $this->assertFalse((new SupervisorOptions('name', 'redis', balance: true))->balancing());
        $this->assertFalse((new SupervisorOptions('name', 'redis', balance: false))->balancing());
    }

    public function testJsonOptionIsPassedToWorkers(): void
    {
        $options = new SupervisorOptions('name', 'redis');
        $this->assertStringNotContainsString('--json', $options->toWorkerCommand());

        $options->json = true;
        $this->assertStringContainsString('--json', $options->toWorkerCommand());
        $this->assertStringContainsString('--json', $options->toSupervisorCommand());
    }

    public function testOptionValuesWithShellSyntaxReachTheCommandAsSingleArguments(): void
    {
        $value = "a b \$HOME; `id` '\"";
        $options = new SupervisorOptions(
            $value,
            $value,
            $value,
            workersName: $value,
            balance: $value,
            backoff: $value,
            autoScalingStrategy: $value,
        );

        SupervisorCommandString::$command = WorkerCommandString::$command = '@php -r '
            . ProcessUtils::escapeArgument('echo json_encode(array_slice($argv, 1));') . ' --';

        $supervisor = json_decode(Process::fromShellCommandline($options->toSupervisorCommand())->mustRun()->getOutput(), true);
        $worker = json_decode(Process::fromShellCommandline($options->toWorkerCommand())->mustRun()->getOutput(), true);

        $this->assertCount(21, $supervisor);
        $this->assertSame([$value, $value, "--workers-name={$value}", "--balance={$value}"], array_slice($supervisor, 0, 4));
        $this->assertContains("--auto-scaling-strategy={$value}", $supervisor);
        $this->assertContains("--backoff={$value}", $supervisor);
        $this->assertContains("--queue={$value}", $supervisor);

        $this->assertCount(13, $worker);
        $this->assertSame([$value, "--name={$value}", "--supervisor={$value}", "--backoff={$value}"], array_slice($worker, 0, 4));
        $this->assertContains("--queue={$value}", $worker);
    }
}
