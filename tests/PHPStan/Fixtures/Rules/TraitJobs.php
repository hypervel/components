<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules;

use Hypervel\Contracts\Queue\ShouldQueue;

class FirstJob implements ShouldQueue
{
    use ChecksJobState;
}

class SecondJob implements ShouldQueue
{
    use ChecksJobState;
}
