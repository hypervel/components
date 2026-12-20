<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing;

use Hypervel\Testing\UnitTestCase;
use Mockery as m;
use Mockery\Exception\InvalidCountException;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine;
use Symfony\Component\Process\Process;

use function dirname;

class UnitTestCaseTest extends UnitTestCase
{
    public function testRunsTestMethodsInACoroutine(): void
    {
        $this->assertNotSame(-1, Coroutine::getCid());
    }

    public function testPhpunitReportsUnexpectedOutputAndUnclosedBuffersInCoroutines(): void
    {
        $process = new Process([
            PHP_BINARY, 'vendor/bin/phpunit', '--no-progress', 'tests/Testing/Fixtures/OutputBufferingFixture.php',
        ], dirname(__DIR__, 2), timeout: 30);
        $process->run();

        $this->assertFalse($process->isSuccessful());
        $output = $process->getOutput();
        $this->assertStringContainsString('OutputBufferingFixture::testUnexpectedOutput', $output);
        $this->assertStringContainsString('unexpected output', $output);
        $this->assertStringContainsString('Test code or tested code did not close its own output buffers', $output);
    }

    public function testFlushesExceptionStateAndVerifiesMockery(): void
    {
        $testCase = new TestableUnitTestCase('placeholder');
        $mock = m::mock();
        $mock->shouldReceive('expected')->once();
        $mock->expected();

        $testCase->finish();

        $this->assertTrue($testCase->exceptionStateFlushed);
        $this->assertSame(1, $testCase->assertionCount());
        $this->assertNull((new ReflectionProperty(m::class, '_container'))->getValue());
    }

    public function testStillVerifiesMockeryWhenExceptionCleanupFails(): void
    {
        $testCase = new TestableUnitTestCase('placeholder');
        $testCase->failExceptionCleanup = true;
        $mock = m::mock();
        $mock->shouldReceive('expected')->once();
        $mock->expected();

        try {
            $testCase->finish();
            $this->fail('Expected exception cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('exception cleanup failed', $exception->getMessage());
        }

        $this->assertSame(1, $testCase->assertionCount());
        $this->assertNull((new ReflectionProperty(m::class, '_container'))->getValue());
    }

    public function testReportsUnmetMockeryExpectations(): void
    {
        $testCase = new TestableUnitTestCase('placeholder');
        m::mock()->shouldReceive('expected')->once();

        $this->expectException(InvalidCountException::class);

        $testCase->finish();
    }
}

class TestableUnitTestCase extends UnitTestCase
{
    public bool $exceptionStateFlushed = false;

    public bool $failExceptionCleanup = false;

    public function placeholder(): void
    {
    }

    public function finish(): void
    {
        $this->tearDown();
    }

    public function assertionCount(): int
    {
        return $this->numberOfAssertionsPerformed();
    }

    protected function flushExceptionHandlerState(): void
    {
        $this->exceptionStateFlushed = true;

        if ($this->failExceptionCleanup) {
            throw new RuntimeException('exception cleanup failed');
        }
    }
}
