<?php

declare(strict_types=1);

namespace Hypervel\Data\Concerns;

use Hypervel\Data\Contracts\WrappableData as WrappableDataContract;
use Hypervel\Data\Support\Wrapping\Wrap;
use Hypervel\Data\Support\Wrapping\WrapType;

use function method_exists;

/**
 * @phpstan-require-implements WrappableDataContract
 */
trait WrappableData
{
    protected ?Wrap $_wrap = null;

    /**
     * Disable wrapping for the data object.
     */
    public function withoutWrapping(): static
    {
        $this->_wrap = new Wrap(WrapType::Disabled);

        return $this;
    }

    /**
     * Wrap the data object with the given key.
     */
    public function wrap(string $key): static
    {
        $this->_wrap = new Wrap(WrapType::Defined, $key);

        return $this;
    }

    /**
     * Get the current wrapping definition.
     */
    public function getWrap(): Wrap
    {
        return $this->_wrap ?? (method_exists($this, 'defaultWrap')
            ? new Wrap(WrapType::Defined, $this->defaultWrap())
            : new Wrap(WrapType::UseGlobal));
    }
}
