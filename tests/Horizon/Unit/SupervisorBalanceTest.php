<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Container\Container;
use Hypervel\Horizon\Contracts\HorizonCommandQueue;
use Hypervel\Horizon\ProcessPool;
use Hypervel\Horizon\Supervisor;
use Hypervel\Horizon\SupervisorOptions;
use Hypervel\Tests\Horizon\UnitTestCase;
use JMac\Testing\Double;

class SupervisorBalanceTest extends UnitTestCase
{
    public function testScaleAndBalanceMatchNumericQueueNames(): void
    {
        $commandQueue = Double::for(HorizonCommandQueue::class)->strict();
        $commandQueue->expects('flush')->with('supervisor-1');

        $container = new Container;
        $container->instance(HorizonCommandQueue::class, $commandQueue);
        Container::setInstance($container);

        $poolZero = Double::for(ProcessPool::class)->strict();
        $poolZero->allows('queue')->returns('0');
        $poolZero->expects('scale')->with(2)->ordered();
        $poolZero->expects('scale')->with(3)->ordered();

        $poolOne = Double::for(ProcessPool::class)->strict();
        $poolOne->allows('queue')->returns('1');
        $poolOne->expects('scale')->with(2)->ordered();
        $poolOne->expects('scale')->with(1)->ordered();

        $supervisor = new Supervisor(new SupervisorOptions('supervisor-1', 'redis', '0,1', balance: 'simple'));
        $supervisor->processPools = collect([$poolZero, $poolOne]);

        $supervisor->scale(4);
        $supervisor->balance(['0' => 3, '1' => 1]);
    }
}
