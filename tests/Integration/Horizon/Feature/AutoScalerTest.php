<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Horizon\Feature;

use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Horizon\AutoScaler;
use Hypervel\Horizon\Contracts\MetricsRepository;
use Hypervel\Horizon\Supervisor;
use Hypervel\Horizon\SupervisorOptions;
use Hypervel\Horizon\SystemProcessCounter;
use Hypervel\Tests\Integration\Horizon\Feature\Fixtures\FakePool;
use Hypervel\Tests\Integration\Horizon\IntegrationTestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

class AutoScalerTest extends IntegrationTestCase
{
    use VerifiesDoubles;

    public function testScalerAttemptsToGetCloserToProperBalanceOnEachIteration(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(20, [
            'first' => ['current' => 10, 'size' => 20, 'runtime' => 10],
            'second' => ['current' => 10, 'size' => 10, 'runtime' => 10],
        ]);

        $scaler->scale($supervisor);

        $this->assertSame(11, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(9, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(12, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(8, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(13, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(7, $supervisor->processPools['second']->totalProcessCount());

        // Assert scaler stays at target values...
        $scaler->scale($supervisor);

        $this->assertSame(13, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(7, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testScalerBalancesNumericQueueNames(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(20, [
            '1' => ['current' => 10, 'size' => 20, 'runtime' => 10],
            '2' => ['current' => 10, 'size' => 10, 'runtime' => 10],
        ]);

        $scaler->scale($supervisor);

        $this->assertSame(11, $supervisor->processPools['1']->totalProcessCount());
        $this->assertSame(9, $supervisor->processPools['2']->totalProcessCount());
    }

    public function testBalanceStaysEvenWhenQueueIsEmpty(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(10, [
            'first' => ['current' => 5, 'size' => 0, 'runtime' => 0],
            'second' => ['current' => 5, 'size' => 0, 'runtime' => 0],
        ]);

        $scaler->scale($supervisor);

        $this->assertSame(4, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(4, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(3, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(3, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(2, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(1, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testBalancerAssignsMoreProcessesOnBusyQueue(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(10, [
            'first' => ['current' => 1, 'size' => 50, 'runtime' => 50],
            'second' => ['current' => 1, 'size' => 0, 'runtime' => 0],
        ]);

        $scaler->scale($supervisor);
        $scaler->scale($supervisor);

        $this->assertSame(3, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);
        $scaler->scale($supervisor);

        $this->assertSame(5, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);
        $scaler->scale($supervisor);

        $this->assertSame(7, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);
        $scaler->scale($supervisor);
        $scaler->scale($supervisor);

        $this->assertSame(9, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testBalancingASingleQueueAssignsItTheMinWorkersWithEmptyQueue(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(5, [
            'first' => ['current' => 2, 'size' => 0, 'runtime' => 0],
        ]);

        $scaler->scale($supervisor);
        $this->assertSame(1, $supervisor->processPools['first']->totalProcessCount());
    }

    public function testScalerWillNotScalePastMaxProcessThresholdUnderHighLoad(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(20, [
            'first' => ['current' => 10, 'size' => 100, 'runtime' => 50],
            'second' => ['current' => 10, 'size' => 100, 'runtime' => 50],
        ]);

        $scaler->scale($supervisor);

        $this->assertSame(10, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(10, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testScalerWillNotScaleBelowMinimumWorkerThreshold(): void
    {
        $external = Double::for(SystemProcessCounter::class)->strict();
        $external->allows('get')->with('name')->returns(5);
        $this->app->instance(SystemProcessCounter::class, $external);

        [$scaler, $supervisor] = $this->with_scaling_scenario(5, [
            'first' => ['current' => 3, 'size' => 1000, 'runtime' => 50],
            'second' => ['current' => 2, 'size' => 1, 'runtime' => 1],
        ], ['minProcesses' => 2]);

        $scaler->scale($supervisor);

        $this->assertSame(3, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(3, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['second']->totalProcessCount());
    }

    /**
     * Create an autoscaler and supervisor for the given queue loads.
     *
     * @return array{0: AutoScaler, 1: Supervisor}
     */
    protected function with_scaling_scenario(int $maxProcesses, array $pools, array $extraOptions = []): array
    {
        // Mock dependencies...
        $queueFactory = Double::for(QueueFactory::class)->strict();
        $metrics = Double::for(MetricsRepository::class)->strict();

        // Create scaler...
        $scaler = new AutoScaler($queueFactory, $metrics);

        // Create Supervisor...
        $options = new SupervisorOptions('name', 'redis', 'default');
        $options->maxProcesses = $maxProcesses;
        $options->balance = 'auto';
        foreach ($extraOptions as $key => $value) {
            $options->{$key} = $value;
        }
        $supervisor = new Supervisor($options);

        // Create process pools...
        $supervisor->processPools = collect($pools)->mapWithKeys(function ($pool, $name) {
            return [$name => new FakePool((string) $name, $pool['current'])];
        });

        // Set stats per pool...
        $queue = Double::for(Queue::class)->strict();
        collect($pools)->each(function ($pool, $name) use ($queue, $metrics) {
            $queue->allows('pendingSize')->with((string) $name)->returns($pool['size']);
            $metrics->allows('runtimeForQueue')->with((string) $name)->returns($pool['runtime']);
        });
        $queueFactory->allows('connection')->with('redis')->returns($queue);

        return [$scaler, $supervisor];
    }

    public function testScalerConsidersMaxShiftAndAttemptsToGetCloserToProperBalanceOnEachIteration(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(150, [
            'first' => ['current' => 75, 'size' => 600, 'runtime' => 75],
            'second' => ['current' => 75, 'size' => 300, 'runtime' => 75],
        ]);

        $supervisor->options->balanceMaxShift = 10;

        $scaler->scale($supervisor);

        $this->assertEquals(85, $supervisor->processPools['first']->totalProcessCount());
        $this->assertEquals(65, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertEquals(95, $supervisor->processPools['first']->totalProcessCount());
        $this->assertEquals(55, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertEquals(100, $supervisor->processPools['first']->totalProcessCount());
        $this->assertEquals(50, $supervisor->processPools['second']->totalProcessCount());

        // Assert scaler stays at target values...
        $scaler->scale($supervisor);

        $this->assertEquals(100, $supervisor->processPools['first']->totalProcessCount());
        $this->assertEquals(50, $supervisor->processPools['second']->totalProcessCount());

        // Assert scaler still stays at target values...
        $scaler->scale($supervisor);

        $this->assertEquals(100, $supervisor->processPools['first']->totalProcessCount());
        $this->assertEquals(50, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testScalerDoesNotPermitGoingToZeroProcessesDespiteExceedingMaxProcesses(): void
    {
        $external = Double::for(SystemProcessCounter::class)->strict();
        $external->allows('get')->with('name')->returns(5);
        $this->app->instance(SystemProcessCounter::class, $external);

        [$scaler, $supervisor] = $this->with_scaling_scenario(15, [
            'first' => ['current' => 16, 'size' => 1, 'runtime' => 1],
            'second' => ['current' => 1, 'size' => 1, 'runtime' => 1],
        ], ['minProcesses' => 1]);

        $scaler->scale($supervisor);

        $this->assertSame(15, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(14, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testScalerAssignsMoreProcessesToQueueWithMoreJobsWhenUsingSizeStrategy(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(100, [
            'first' => ['current' => 50, 'size' => 1000, 'runtime' => 10],
            'second' => ['current' => 50, 'size' => 500, 'runtime' => 1000],
        ], ['autoScalingStrategy' => 'size']);

        $scaler->scale($supervisor);

        $this->assertSame(51, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(49, $supervisor->processPools['second']->totalProcessCount());

        $scaler->scale($supervisor);

        $this->assertSame(52, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(48, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testScalerAssignsProcessesUsingLogarithmicQueueSizes(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(10, [
            'first' => ['current' => 1, 'size' => 999, 'runtime' => 10],
            'second' => ['current' => 1, 'size' => 99, 'runtime' => 10],
            'third' => ['current' => 1, 'size' => 99, 'runtime' => 10],
            'fourth' => ['current' => 1, 'size' => 99, 'runtime' => 10],
            'fifth' => ['current' => 1, 'size' => 9, 'runtime' => 10],
        ], ['autoScalingStrategy' => 'log', 'balanceMaxShift' => 10]);

        $scaler->scale($supervisor);

        $this->assertSame(3, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['second']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['third']->totalProcessCount());
        $this->assertSame(2, $supervisor->processPools['fourth']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['fifth']->totalProcessCount());
    }

    #[DataProvider('busyQueueRuntimes')]
    public function testLogarithmicScalingAllocatesMoreWorkersToSmallerBusyQueueThanSizeScaling(int $runtime): void
    {
        $queues = [
            'A' => ['current' => 1, 'size' => 946, 'runtime' => $runtime],
            'B' => ['current' => 1, 'size' => 13702, 'runtime' => $runtime],
            'C' => ['current' => 1, 'size' => 0, 'runtime' => 0],
        ];

        [$sizeScaler, $sizeSupervisor] = $this->with_scaling_scenario(25, $queues, [
            'autoScalingStrategy' => 'size',
            'balanceMaxShift' => 25,
        ]);

        $sizeScaler->scale($sizeSupervisor);

        $this->assertSame(2, $sizeSupervisor->processPools['A']->totalProcessCount());
        $this->assertSame(22, $sizeSupervisor->processPools['B']->totalProcessCount());
        $this->assertSame(1, $sizeSupervisor->processPools['C']->totalProcessCount());
        $this->assertSame(25, $sizeSupervisor->totalProcessCount());

        [$logScaler, $logSupervisor] = $this->with_scaling_scenario(25, $queues, [
            'autoScalingStrategy' => 'log',
            'balanceMaxShift' => 25,
        ]);

        $logScaler->scale($logSupervisor);

        $this->assertSame(11, $logSupervisor->processPools['A']->totalProcessCount());
        $this->assertSame(13, $logSupervisor->processPools['B']->totalProcessCount());
        $this->assertSame(1, $logSupervisor->processPools['C']->totalProcessCount());
        $this->assertSame(25, $logSupervisor->totalProcessCount());
    }

    /**
     * Get the runtimes recorded for the busy queues.
     */
    public static function busyQueueRuntimes(): array
    {
        return [
            'recorded runtimes' => [1],
            'no recorded runtimes' => [0],
        ];
    }

    public function testLogarithmicScalingIsBasedOnQueueSizeInsteadOfRuntime(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(3, [
            'first' => ['current' => 1, 'size' => 99, 'runtime' => 1],
            'second' => ['current' => 1, 'size' => 9, 'runtime' => 1000],
        ], ['autoScalingStrategy' => 'log']);

        $scaler->scale($supervisor);

        $this->assertSame(2, $supervisor->processPools['first']->totalProcessCount());
        $this->assertSame(1, $supervisor->processPools['second']->totalProcessCount());
    }

    public function testScalerWorksWithASingleProcessPool(): void
    {
        [$scaler, $supervisor] = $this->with_scaling_scenario(10, [
            'default' => ['current' => 10, 'size' => 1, 'runtime' => 0],
        ], ['balance' => false]);

        $scaler->scale($supervisor);

        $this->assertSame(9, $supervisor->processPools['default']->totalProcessCount());

        [$scaler, $supervisor] = $this->with_scaling_scenario(10, [
            'default' => ['current' => 10, 'size' => 5, 'runtime' => 1000],
        ], ['balance' => false]);

        $scaler->scale($supervisor);

        $this->assertSame(9, $supervisor->processPools['default']->totalProcessCount());

        [$scaler, $supervisor] = $this->with_scaling_scenario(10, [
            'default' => ['current' => 5, 'size' => 11, 'runtime' => 1000],
        ], ['balance' => false]);

        $scaler->scale($supervisor);

        $this->assertSame(6, $supervisor->processPools['default']->totalProcessCount());
    }
}
