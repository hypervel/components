<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Validation;

/**
 * @deprecated see ValidationRule
 */
interface Rule
{
    /**
     * Determine if the validation rule passes.
     */
    public function passes(string $attribute, mixed $value): bool;

    /**
     * Get the validation error message.
     *
     * @return array<array-key, string>|string
     */
    public function message(): array|string;
}
