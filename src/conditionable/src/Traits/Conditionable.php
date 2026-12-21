<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use Closure;
use Hypervel\Support\HigherOrderWhenProxy;

use function func_num_args;

trait Conditionable
{
    /**
     * Apply the callback if the given "value" is (or resolves to) truthy.
     *
     * @template TWhenParameter
     * @template TWhenReturnType = never
     *
     * @param null|(Closure($this): TWhenParameter)|TWhenParameter $value
     * @param null|(callable($this, TWhenParameter): (null|TWhenReturnType|void)) $callback
     * @param null|(callable($this, TWhenParameter): (null|TWhenReturnType|void)) $default
     * @return ($callback is null ? ($default is null ? $this|HigherOrderWhenProxy<$this, bool>|TWhenReturnType : $this|TWhenReturnType) : $this|TWhenReturnType)
     */
    public function when(mixed $value = null, ?callable $callback = null, ?callable $default = null): mixed
    {
        $value = $value instanceof Closure ? $value($this) : $value;

        if (func_num_args() === 0) {
            return new HigherOrderWhenProxy($this);
        }

        if (func_num_args() === 1) {
            return (new HigherOrderWhenProxy($this))->condition($value);
        }

        // Both when() and unless() allow a default without a primary callback. Laravel can call null here.
        $callback = $value ? $callback : $default;

        /** @var null|TWhenReturnType $result */
        $result = $callback === null ? null : $callback($this, $value);

        return $result ?? $this;
    }

    /**
     * Apply the callback if the given "value" is (or resolves to) falsy.
     *
     * @template TUnlessParameter
     * @template TUnlessReturnType = never
     *
     * @param null|(Closure($this): TUnlessParameter)|TUnlessParameter $value
     * @param null|(callable($this, TUnlessParameter): (null|TUnlessReturnType|void)) $callback
     * @param null|(callable($this, TUnlessParameter): (null|TUnlessReturnType|void)) $default
     * @return ($callback is null ? ($default is null ? $this|HigherOrderWhenProxy<$this, bool>|TUnlessReturnType : $this|TUnlessReturnType) : $this|TUnlessReturnType)
     */
    public function unless(mixed $value = null, ?callable $callback = null, ?callable $default = null): mixed
    {
        $value = $value instanceof Closure ? $value($this) : $value;

        if (func_num_args() === 0) {
            return (new HigherOrderWhenProxy($this))->negateConditionOnCapture();
        }

        if (func_num_args() === 1) {
            return (new HigherOrderWhenProxy($this))->condition(! $value);
        }

        $callback = $value ? $default : $callback;

        /** @var null|TUnlessReturnType $result */
        $result = $callback === null ? null : $callback($this, $value);

        return $result ?? $this;
    }
}
