<?php

declare(strict_types=1);

namespace Hypervel\Testing\Constraints;

use PHPUnit\Framework\Constraint\Constraint;

use function sprintf;
use function strlen;
use function strpos;

class SeeInOrder extends Constraint
{
    /**
     * The last value that failed to pass validation.
     */
    protected ?string $failedValue = null;

    /**
     * Create a new constraint instance.
     *
     * @param string $content The string under validation
     */
    public function __construct(
        protected string $content
    ) {
    }

    /**
     * Determine if the rule passes validation.
     *
     * @param array<int, string> $values
     */
    public function matches(mixed $values): bool
    {
        $position = 0;

        foreach ($values as $value) {
            $valuePosition = strpos($this->content, $value, $position);
            if ($value === '' || $valuePosition === false) {
                $this->failedValue = $value;

                return false;
            }

            $position = $valuePosition + strlen($value);
        }

        return $values !== [];
    }

    /**
     * Get the description of the failure.
     *
     * @param array<int, string> $values
     */
    public function failureDescription(mixed $values): string
    {
        if ($values === [] || $this->failedValue === '') {
            return 'the expected sequence contains at least one substring and no empty strings';
        }

        return sprintf(
            '\'%s\' contains "%s" in specified order',
            $this->content,
            $this->failedValue
        );
    }

    /**
     * Get a string representation of the object.
     */
    public function toString(): string
    {
        return static::class;
    }
}
