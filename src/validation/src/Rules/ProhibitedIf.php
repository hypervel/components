<?php

declare(strict_types=1);

namespace Hypervel\Validation\Rules;

use Closure;
use Hypervel\Contracts\Container\Transient;
use Stringable;

use function call_user_func;
use function is_callable;

class ProhibitedIf implements Stringable, Transient
{
    /**
     * The condition that validates the attribute.
     *
     * @var bool|(Closure(): bool)
     */
    public bool|Closure $condition;

    /**
     * Create a new prohibited validation rule based on a condition.
     *
     * @param bool|(Closure(): bool) $condition
     */
    public function __construct(bool|Closure $condition)
    {
        $this->condition = $condition;
    }

    /**
     * Convert the rule to a validation string.
     */
    public function __toString(): string
    {
        if (is_callable($this->condition)) {
            return call_user_func($this->condition) ? 'prohibited' : '';
        }

        return $this->condition ? 'prohibited' : '';
    }
}
