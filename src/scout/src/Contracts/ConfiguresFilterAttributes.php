<?php

declare(strict_types=1);

namespace Hypervel\Scout\Contracts;

/**
 * Contract for engines that configure filter-only attributes in index settings.
 */
interface ConfiguresFilterAttributes
{
    /**
     * Configure the given attribute as filter-only within the engine's index settings.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public function configureFilterAttribute(array $settings, string $attribute): array;
}
