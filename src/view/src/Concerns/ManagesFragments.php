<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\View\RenderState;
use InvalidArgumentException;

use function array_pop;
use function ob_get_clean;
use function ob_start;

trait ManagesFragments
{
    /**
     * Start injecting content into a fragment.
     */
    public function startFragment(string $fragment): void
    {
        if (ob_start()) {
            RenderState::current()->fragmentStack[] = $fragment;
        }
    }

    /**
     * Stop injecting content into a fragment.
     *
     * @throws InvalidArgumentException
     */
    public function stopFragment(): string
    {
        $state = RenderState::existing();

        if (empty($state->fragmentStack)) {
            throw new InvalidArgumentException('Cannot end a fragment without first starting one.');
        }

        $last = array_pop($state->fragmentStack);

        // @phpstan-ignore return.type (the buffer opened when the fragment started is still active), assign.propertyType (the buffer opened when the fragment started is still active)
        return $state->fragments[$last] = ob_get_clean();
    }

    /**
     * Get the contents of a fragment.
     */
    public function getFragment(string $name, ?string $default = null): mixed
    {
        return $this->getFragments()[$name] ?? $default;
    }

    /**
     * Get the entire array of rendered fragments.
     *
     * @return array<string, string>
     */
    public function getFragments(): array
    {
        return RenderState::existing()->fragments ?? [];
    }

    /**
     * Flush all of the fragments.
     */
    public function flushFragments(): void
    {
        if ($state = RenderState::existing()) {
            $state->fragments = [];
            $state->fragmentStack = [];
        }
    }
}
