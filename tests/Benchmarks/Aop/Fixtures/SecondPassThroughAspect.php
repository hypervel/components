<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Aop\Fixtures;

use Hypervel\Di\Aop\AbstractAspect;
use Hypervel\Di\Aop\ProceedingJoinPoint;

class SecondPassThroughAspect extends AbstractAspect
{
    public array $classes = [Target::class . '::threeAspects'];

    public function process(ProceedingJoinPoint $proceedingJoinPoint): mixed
    {
        return $proceedingJoinPoint->process();
    }
}
