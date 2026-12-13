<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts;

interface Question
{
    /**
     * Get the question as a provider-neutral array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
