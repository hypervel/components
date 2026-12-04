<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Concurrency;

use Hypervel\Ssh\Exceptions\SshException;

class CancellationRegistry
{
    /**
     * @var array<string, array<string, AsyncOperation>>
     */
    protected array $operationsByGroup = [];

    /**
     * Register an async operation.
     */
    public function register(AsyncOperation $operation): void
    {
        $group = $operation->group();

        if ($group === null) {
            return;
        }

        if (isset($this->operationsByGroup[$group][$operation->id()])) {
            throw new SshException("An SSH async operation [{$operation->id()}] is already registered in local group [{$group}].");
        }

        $this->operationsByGroup[$group][$operation->id()] = $operation;
    }

    /**
     * Unregister an async operation.
     */
    public function unregister(AsyncOperation $operation): void
    {
        $group = $operation->group();

        if ($group === null) {
            return;
        }

        unset($this->operationsByGroup[$group][$operation->id()]);

        if (($this->operationsByGroup[$group] ?? []) === []) {
            unset($this->operationsByGroup[$group]);
        }
    }

    /**
     * Cancel every registered operation in a group.
     */
    public function cancelLocalGroup(string $group): void
    {
        foreach ($this->operationsByGroup[$group] ?? [] as $operation) {
            $operation->cancel();
        }
    }
}
