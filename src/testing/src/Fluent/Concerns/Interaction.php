<?php

declare(strict_types=1);

namespace Hypervel\Testing\Fluent\Concerns;

use Hypervel\Support\Str;
use PHPUnit\Framework\Assert as PHPUnit;

use function array_diff_key;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function sprintf;

trait Interaction
{
    /**
     * The list of interacted properties.
     *
     * @var array<array-key, true>
     */
    protected array $interacted = [];

    /**
     * Mark the property as interacted.
     */
    protected function interactsWith(string|int $key): void
    {
        $property = array_key_exists($key, $this->prop()) ? $key : Str::before((string) $key, '.');
        $this->interacted[$property] = true;
    }

    /**
     * Assert that all properties have been interacted with.
     */
    public function interacted(): void
    {
        PHPUnit::assertSame(
            [],
            array_keys(array_diff_key($this->prop(), $this->interacted)),
            $this->path !== null
                ? sprintf('Unexpected properties were found in scope [%s].', $this->path)
                : 'Unexpected properties were found on the root level.'
        );
    }

    /**
     * Disable the interaction check.
     *
     * @return $this
     */
    public function etc(): static
    {
        $this->interacted = array_fill_keys(array_keys($this->prop()), true);

        return $this;
    }

    /**
     * Retrieve a prop within the current scope using "dot" notation.
     */
    abstract protected function prop(?string $key = null): mixed;
}
