<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Rules;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\Factory;

use function is_string;

class JmesPathExpression implements ValidationRule
{
    /**
     * Create a new rule instance.
     *
     * @param null|ExpressionLimits $limits The limits to apply, or null for the configured limits
     * @param bool $associative Whether the expression will search PHP arrays rather than stdClass objects
     */
    public function __construct(
        protected ?ExpressionLimits $limits = null,
        protected bool $associative = false,
    ) {
    }

    /**
     * Run the validation rule.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('The :attribute field must be a string.');

            return;
        }

        $messages = Container::getInstance()
            ->make(Factory::class)
            ->validate($value, $this->limits, $this->associative);

        foreach ($messages as $message) {
            $fail($message);
        }
    }
}
