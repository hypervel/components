<?php

declare(strict_types=1);

namespace Hypervel\Data\Support\Validation;

use Closure;
use Hypervel\Contracts\Validation\ValidationRule;

use function is_int;
use function str_ends_with;

class EnsureSupportedCollectionKey implements ValidationRule
{
    /**
     * Indicates whether the rule should be implicit.
     */
    public bool $implicit = true;

    /**
     * Determine if the given collection key can be written as a validation rule path.
     */
    public static function supports(int|string $key): bool
    {
        // Unlike Spatie, Hypervel escapes literal `*` via ValidationData, so only a trailing `\` conflicts with `\.` escaping.
        return is_int($key) || ! str_ends_with($key, '\\');
    }

    /**
     * Run the validation rule.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::supports($attribute)) {
            $fail('The :attribute key must not end with a backslash.');
        }
    }
}
