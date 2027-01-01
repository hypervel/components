<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Rules;

use Closure;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\JmesPath;

use function is_string;

final readonly class JmesPathExpression implements ValidationRule
{
    /**
     * Create a new rule instance.
     *
     * @param null|ExpressionLimits $limits The limits to apply, or null for the configured limits
     * @param bool $associative Whether the expression will search PHP arrays rather than stdClass objects
     */
    public function __construct(
        private JmesPath $jmespath,
        private ?ExpressionLimits $limits = null,
        private bool $associative = false,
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

        foreach ($this->jmespath->validate($value, $this->limits, $this->associative) as $message) {
            $fail($message);
        }
    }
}
