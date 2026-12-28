<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Testing\Data;

use Hypervel\Testbench\TestCase;

use function Hypervel\Testbench\artisan;

class ConsoleTest extends TestCase
{
    public function inspect(): void
    {
        sleep(1);
        $this->artisan('env');
        (void) $this->artisan('env');
        artisan($this, 'env');
    }
}
