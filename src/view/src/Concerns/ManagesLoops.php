<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\Support\LazyCollection;
use Hypervel\View\RenderState;
use stdClass;

use function array_last;
use function array_pop;
use function count;
use function is_countable;

trait ManagesLoops
{
    /**
     * Add new loop to the stack.
     */
    public function addLoop(mixed $data): void
    {
        $length = is_countable($data) && ! $data instanceof LazyCollection
            ? count($data)
            : null;

        $state = RenderState::current();
        $parent = array_last($state->loops);

        $state->loops[] = [
            'iteration' => 0,
            'index' => 0,
            'remaining' => $length,
            'count' => $length,
            'first' => true,
            'last' => isset($length) ? $length === 1 : null,
            'odd' => false,
            'even' => true,
            'depth' => count($state->loops) + 1,
            'parent' => $parent ? (object) $parent : null,
        ];
    }

    /**
     * Increment the top loop's indices.
     */
    public function incrementLoopIndices(): void
    {
        $state = RenderState::current();
        $loop = &$state->loops[count($state->loops) - 1];

        $loop['index'] = $loop['iteration']++;
        $loop['first'] = $loop['index'] === 0;
        $loop['odd'] = ! $loop['odd'];
        $loop['even'] = ! $loop['even'];

        if (isset($loop['remaining'])) {
            $loop['last'] = --$loop['remaining'] === 0;
        }
    }

    /**
     * Pop a loop from the top of the loop stack.
     */
    public function popLoop(): void
    {
        if ($state = RenderState::existing()) {
            array_pop($state->loops);
        }
    }

    /**
     * Get an instance of the last loop in the stack.
     */
    public function getLastLoop(): ?stdClass
    {
        $loop = array_last(RenderState::existing()->loops ?? []);

        return $loop ? (object) $loop : null;
    }

    /**
     * Get the entire loop stack.
     *
     * @return list<array{iteration: int, index: int, remaining: ?int, count: ?int, first: bool, last: ?bool, odd: bool, even: bool, depth: int, parent: ?stdClass}>
     */
    public function getLoopStack(): array
    {
        return RenderState::existing()->loops ?? [];
    }

    /**
     * Flush the loop stack.
     */
    protected function flushLoops(): void
    {
        if ($state = RenderState::existing()) {
            $state->loops = [];
        }
    }
}
