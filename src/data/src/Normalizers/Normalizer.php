<?php

declare(strict_types=1);

namespace Hypervel\Data\Normalizers;

use Hypervel\Data\Normalizers\Normalized\Normalized;

interface Normalizer
{
    /**
     * Normalize a source value.
     *
     * @return null|array<array-key, mixed>|Normalized
     */
    public function normalize(mixed $value): array|Normalized|null;
}
