<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench;

use Hypervel\Testbench\TestCase;

use function ob_flush;

class CoroutineOutputTest extends TestCase
{
    /**
     * Produce output in PHPUnit's context and a separate setup coroutine.
     */
    protected function setUp(): void
    {
        parent::setUp();

        echo 'outside ';
        $this->runInCoroutine(static function (): void {
            echo 'setup ';
        });
    }

    public function testOutputIsCapturedAcrossCoroutineBoundariesAndFlushes(): void
    {
        $this->expectOutputString('outside setup test teardown');

        echo 'test ';
        ob_flush();

        $this->assertSame('outside setup test ', $this->getActualOutputForAssertion());
    }

    /**
     * Produce output before PHPUnit verifies the expectation.
     */
    protected function tearDownInCoroutine(): void
    {
        echo 'teardown';
    }
}
