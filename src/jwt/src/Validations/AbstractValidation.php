<?php

declare(strict_types=1);

namespace Hypervel\Jwt\Validations;

use DateTimeImmutable;
use Hypervel\Jwt\Contracts\ValidationContract;

abstract class AbstractValidation implements ValidationContract
{
    /**
     * Create a new validation instance.
     *
     * @param array<string, mixed> $config
     */
    public function __construct(
        protected array $config = []
    ) {
    }

    /**
     * Validate the payload.
     */
    abstract public function validate(array $payload): void;

    /**
     * Create a date from a claim timestamp.
     */
    protected function timestamp(int $timestamp): DateTimeImmutable
    {
        // The date is only compared with the current time, which a native date does at a fraction of Carbon's cost.
        return DateTimeImmutable::createFromTimestamp($timestamp);
    }
}
