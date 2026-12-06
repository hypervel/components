<?php

declare(strict_types=1);

namespace Hypervel\Tests\Pipeline\Fixtures;

use Hypervel\Pipeline\Pipeline;

use function is_int;

class FooPipeline extends Pipeline
{
    protected function handleCarry(mixed $carry): mixed
    {
        $carry = parent::handleCarry($carry);
        if (is_int($carry)) {
            $carry += 2;
        }

        return $carry;
    }
}
