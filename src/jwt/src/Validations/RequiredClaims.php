<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Validations;

use Hypervel\Jwt\Exceptions\TokenInvalidException;

use function array_diff;
use function array_keys;
use function array_values;
use function json_encode;

class RequiredClaims extends AbstractValidation
{
    /**
     * Validate that the payload contains every required claim.
     */
    public function validate(array $payload): void
    {
        if (! $required = $this->config['required_claims'] ?? []) {
            return;
        }

        if (! $missingKeys = array_diff($required, array_keys($payload))) {
            return;
        }

        throw new TokenInvalidException('Claims are missing: ' . json_encode(array_values($missingKeys)));
    }
}
