<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\Fixtures;

use Hypervel\Tests\TestCase;

use function ob_start;

class OutputBufferingFixture extends TestCase
{
    public function testUnexpectedOutput(): void
    {
        $this->expectOutputString('');

        echo 'unexpected output';
    }

    public function testUnclosedBuffer(): void
    {
        ob_start();
    }
}
