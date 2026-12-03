<?php

declare(strict_types=1);

use Hypervel\Tests\PHPStan\Rules\Queue\Data\RegularJob;

class Bus
{
    public static function batch(array $jobs): void
    {
    }
}

Bus::batch([new RegularJob(1)]);
