<?php

declare(strict_types=1);

namespace Hypervel\Data\Contracts;

interface AppendableData
{
    /**
     * Get the additional data defined by the data object.
     *
     * @return array<array-key, mixed>
     */
    public function with(): array;

    /**
     * Add top-level data to the response.
     *
     * @param array<array-key, mixed> $additional
     */
    public function additional(array $additional): static;

    /**
     * Get the additional response data.
     *
     * @return array<array-key, mixed>
     */
    public function getAdditionalData(): array;
}
