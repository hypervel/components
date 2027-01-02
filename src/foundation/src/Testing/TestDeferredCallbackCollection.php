<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing;

use Hypervel\Support\Defer\DeferredCallbackCollection;

/** @internal */
final class TestDeferredCallbackCollection extends DeferredCallbackCollection
{
    public function __construct(private readonly DeferredCallbackMode $mode)
    {
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($this->mode->immediate) {
            $value();

            return;
        }

        parent::offsetSet($offset, $value);
    }
}
