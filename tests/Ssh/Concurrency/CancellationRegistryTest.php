<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Concurrency;

use Hypervel\Ssh\Concurrency\AsyncOperation;
use Hypervel\Ssh\Concurrency\CancellationRegistry;
use Hypervel\Ssh\Exceptions\SshException;
use Hypervel\Tests\TestCase;

class CancellationRegistryTest extends TestCase
{
    /**
     * Assert duplicate local group identities cannot replace a live operation.
     */
    public function testDuplicateGroupAndOperationIdIsRejectedWithoutOverwritingTheOriginal(): void
    {
        $registry = new CancellationRegistry;
        $original = new AsyncOperation('operation-1', 'runbook:1');
        $duplicate = new AsyncOperation('operation-1', 'runbook:1');
        $registry->register($original);

        try {
            $registry->register($duplicate);
            $this->fail('Expected duplicate local SSH operation registration to fail.');
        } catch (SshException $exception) {
            $this->assertSame(
                'An SSH async operation [operation-1] is already registered in local group [runbook:1].',
                $exception->getMessage(),
            );
        }

        $registry->cancelLocalGroup('runbook:1');

        $this->assertTrue($original->cancelled());
        $this->assertFalse($duplicate->cancelled());
    }

    /**
     * Assert local group cancellation does not reach another group.
     */
    public function testCancellationIsScopedToTheLocalGroup(): void
    {
        $registry = new CancellationRegistry;
        $first = new AsyncOperation('shared-id', 'runbook:1');
        $second = new AsyncOperation('shared-id', 'runbook:2');
        $registry->register($first);
        $registry->register($second);

        $registry->cancelLocalGroup('runbook:1');

        $this->assertTrue($first->cancelled());
        $this->assertFalse($second->cancelled());
    }

    /**
     * Assert unregistering an operation drains only its own local identity.
     */
    public function testUnregisterRemovesOnlyTheMatchingOperation(): void
    {
        $registry = new CancellationRegistry;
        $first = new AsyncOperation('operation-1', 'runbook:1');
        $second = new AsyncOperation('operation-2', 'runbook:1');
        $registry->register($first);
        $registry->register($second);

        $registry->unregister($first);
        $registry->cancelLocalGroup('runbook:1');

        $this->assertFalse($first->cancelled());
        $this->assertTrue($second->cancelled());
    }
}
