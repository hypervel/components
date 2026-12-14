<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh;

use Hypervel\Engine\Exceptions\CoroutineCreateException;
use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Concurrency\CancellationRegistry;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Ssh\SshManager;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Swoole\Coroutine as SwooleCoroutine;

use function array_map;
use function array_sum;

class PendingConnectionCreateFailureTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    #[RunInSeparateProcess]
    public function testCoroutineCreationFailureUnregistersTheOperation(): void
    {
        SwooleCoroutine::set(['max_coroutine' => 1]);
        SwooleCoroutine\run(function (): void {
            $registry = new PendingConnectionCreateFailureTestRegistry;
            $connection = new PendingConnection(
                new PendingConnectionCreateFailureTestManager($registry),
                'node.internal',
            );

            try {
                $connection->group('runbook:1')->runAsync('uptime');
                $this->fail('Expected coroutine creation to fail.');
            } catch (CoroutineCreateException) {
                $this->assertSame(1, $registry->registerAttempts);
                $this->assertSame(1, $registry->unregisterAttempts);
                $this->assertSame(0, $registry->operationCount());
            }
        });
    }
}

class PendingConnectionCreateFailureTestManager extends SshManager
{
    public function __construct(
        protected CancellationRegistry $registry,
    ) {
    }

    /**
     * Get the test SSH port.
     */
    public function defaultPort(): int
    {
        return 22;
    }

    /**
     * Get the test cancellation registry.
     */
    public function cancellationRegistry(): CancellationRegistry
    {
        return $this->registry;
    }
}

class PendingConnectionCreateFailureTestRegistry extends CancellationRegistry
{
    public int $registerAttempts = 0;

    public int $unregisterAttempts = 0;

    /**
     * Register an async operation.
     */
    public function register(AsyncOperation $operation): void
    {
        ++$this->registerAttempts;

        parent::register($operation);
    }

    /**
     * Unregister an async operation.
     */
    public function unregister(AsyncOperation $operation): void
    {
        ++$this->unregisterAttempts;

        parent::unregister($operation);
    }

    /**
     * Get the number of registered operations.
     */
    public function operationCount(): int
    {
        return array_sum(array_map(count(...), $this->operationsByGroup));
    }
}
