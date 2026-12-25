<?php

declare(strict_types=1);

namespace Hypervel\Process;

use Hypervel\Contracts\Process\ProcessResult as ProcessResultContract;
use OutOfBoundsException;

use function array_shift;
use function count;
use function is_array;
use function is_string;

class FakeProcessSequence
{
    /**
     * Indicates that invoking this sequence when it is empty should throw an exception.
     *
     * Not a constructor parameter — controlled exclusively via whenEmpty()/dontFailWhenEmpty()
     * to match Laravel's public API contract.
     */
    protected bool $failWhenEmpty = true;

    /**
     * The response that should be returned when the sequence is empty.
     */
    protected FakeProcessDescription|ProcessResultContract|null $emptyProcess = null;

    /**
     * The process results and descriptions in the sequence.
     *
     * @var list<FakeProcessDescription|ProcessResultContract>
     */
    protected array $processes = [];

    /**
     * Create a new fake process sequence instance.
     *
     * @param array<int, array<int, string>|FakeProcessDescription|ProcessResultContract|string> $processes
     */
    public function __construct(array $processes = [])
    {
        foreach ($processes as $process) {
            $this->processes[] = $this->toProcessResult($process);
        }
    }

    /**
     * Push a new process result or description onto the sequence.
     *
     * @param array<int, string>|FakeProcessDescription|ProcessResultContract|string $process
     * @return $this
     */
    public function push(array|FakeProcessDescription|ProcessResultContract|string $process): static
    {
        $this->processes[] = $this->toProcessResult($process);

        return $this;
    }

    /**
     * Make the sequence return a default result when it is empty.
     *
     * @param array<int, string>|FakeProcessDescription|ProcessResultContract|string $process
     * @return $this
     */
    public function whenEmpty(array|FakeProcessDescription|ProcessResultContract|string $process): static
    {
        $this->failWhenEmpty = false;
        $this->emptyProcess = $this->toProcessResult($process);

        return $this;
    }

    /**
     * Convert the given result into an actual process result or description.
     *
     * @param array<int, string>|FakeProcessDescription|ProcessResultContract|string $process
     */
    protected function toProcessResult(array|FakeProcessDescription|ProcessResultContract|string $process): FakeProcessDescription|ProcessResultContract
    {
        return is_array($process) || is_string($process)
            ? new FakeProcessResult(output: $process)
            : $process;
    }

    /**
     * Make the sequence return a default result when it is empty.
     *
     * @return $this
     */
    public function dontFailWhenEmpty(): static
    {
        return $this->whenEmpty(new FakeProcessResult);
    }

    /**
     * Indicate that this sequence has depleted all of its process results.
     */
    public function isEmpty(): bool
    {
        return count($this->processes) === 0;
    }

    /**
     * Get the next process in the sequence.
     *
     * @throws OutOfBoundsException
     */
    public function __invoke(): FakeProcessDescription|ProcessResultContract
    {
        if ($this->processes === []) {
            if ($this->failWhenEmpty) {
                throw new OutOfBoundsException('A process was invoked, but the process result sequence is empty.');
            }

            return $this->emptyProcess ?? new FakeProcessResult;
        }

        return array_shift($this->processes);
    }
}
