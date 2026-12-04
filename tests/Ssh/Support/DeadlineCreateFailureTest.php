<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Support;

use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Ssh\Support\Deadline;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Swoole\Coroutine as SwooleCoroutine;

class DeadlineCreateFailureTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[RunInSeparateProcess]
    public function testCoroutineCreationFailurePropagatesWithoutRunningTheOperation(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);
        SwooleCoroutine\run(function (): void {
            $operationRan = false;

            try {
                (new Deadline)->run(function () use (&$operationRan): void {
                    $operationRan = true;
                }, 1, 'operation');
                $this->fail('Expected coroutine creation to fail.');
            } catch (CoroutineCreateException) {
                $this->assertFalse($operationRan);
            }
        });
    }
}
