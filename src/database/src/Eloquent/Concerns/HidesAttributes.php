<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Concerns;

use Closure;
use Hypervel\Database\Eloquent\Attributes\Hidden;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Attributes\Visible;

use function array_diff;
use function array_merge;
use function array_unique;
use function array_values;
use function func_get_args;
use function func_num_args;
use function is_array;

trait HidesAttributes
{
    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected array $hidden = [];

    /**
     * The attributes that should be visible in serialization.
     *
     * @var array<int, string>
     */
    protected array $visible = [];

    /**
     * Initialize the HidesAttributes trait.
     */
    #[Initialize]
    public function initializeHidesAttributes(): void
    {
        if ($this->modelClassAttributesInitialized) {
            return;
        }

        $this->mergeHidden(static::resolveClassAttribute(Hidden::class, 'columns') ?? []);
        $this->mergeVisible(static::resolveClassAttribute(Visible::class, 'columns') ?? []);
    }

    /**
     * Get the hidden attributes for the model.
     *
     * @return array<int, string>
     */
    public function getHidden(): array
    {
        return $this->hidden;
    }

    /**
     * Set the hidden attributes for the model.
     *
     * @param array<int, string> $hidden
     * @return $this
     */
    public function setHidden(array $hidden): static
    {
        $this->hidden = $hidden;

        return $this;
    }

    /**
     * Merge new hidden attributes with existing hidden attributes on the model.
     *
     * @param array<int, string> $hidden
     * @return $this
     */
    public function mergeHidden(array $hidden): static
    {
        if ($hidden === []) {
            return $this;
        }

        $this->hidden = array_values(array_unique(array_merge($this->hidden, $hidden)));

        return $this;
    }

    /**
     * Get the visible attributes for the model.
     *
     * @return array<int, string>
     */
    public function getVisible(): array
    {
        return $this->visible;
    }

    /**
     * Set the visible attributes for the model.
     *
     * @param array<int, string> $visible
     * @return $this
     */
    public function setVisible(array $visible): static
    {
        $this->visible = $visible;

        return $this;
    }

    /**
     * Merge new visible attributes with existing visible attributes on the model.
     *
     * @param array<int, string> $visible
     * @return $this
     */
    public function mergeVisible(array $visible): static
    {
        if ($visible === []) {
            return $this;
        }

        $this->visible = array_values(array_unique(array_merge($this->visible, $visible)));

        return $this;
    }

    /**
     * Make the given, typically hidden, attributes visible.
     *
     * @param null|array<int, string>|string $attributes
     * @return $this
     */
    public function makeVisible(array|string|null $attributes): static
    {
        // Unlike Laravel, a null names no attribute: as a name of its own it breaks the next serialization.
        $attributes = is_array($attributes) || ($attributes === null && func_num_args() === 1) ? (array) $attributes : func_get_args();

        $this->hidden = array_diff($this->hidden, $attributes);

        if (! empty($this->visible)) {
            $this->visible = array_values(array_unique(array_merge($this->visible, $attributes)));
        }

        return $this;
    }

    /**
     * Make the given, typically hidden, attributes visible if the given truth test passes.
     *
     * @param null|array<int, string>|string $attributes
     * @return $this
     */
    public function makeVisibleIf(bool|Closure $condition, array|string|null $attributes): static
    {
        return value($condition, $this) ? $this->makeVisible($attributes) : $this;
    }

    /**
     * Make the given, typically visible, attributes hidden.
     *
     * @param null|array<int, string>|string $attributes
     * @return $this
     */
    public function makeHidden(array|string|null $attributes): static
    {
        // Unlike Laravel, a null names no attribute: as a name of its own it breaks the next serialization.
        $this->hidden = array_values(array_unique(array_merge(
            $this->hidden,
            is_array($attributes) || ($attributes === null && func_num_args() === 1) ? (array) $attributes : func_get_args()
        )));

        return $this;
    }

    /**
     * Make the given, typically visible, attributes hidden if the given truth test passes.
     *
     * @param null|array<int, string>|string $attributes
     * @return $this
     */
    public function makeHiddenIf(bool|Closure $condition, array|string|null $attributes): static
    {
        return value($condition, $this) ? $this->makeHidden($attributes) : $this;
    }
}
