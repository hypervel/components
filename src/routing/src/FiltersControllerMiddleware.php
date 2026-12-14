<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use function in_array;

trait FiltersControllerMiddleware
{
    /**
     * Determine if the given options exclude a particular method.
     *
     * @param array<string, mixed> $options
     */
    public static function methodExcludedByOptions(string $method, array $options): bool
    {
        return (isset($options['only']) && ! in_array($method, (array) $options['only'], true))
               || (! empty($options['except']) && in_array($method, (array) $options['except'], true));
    }
}
