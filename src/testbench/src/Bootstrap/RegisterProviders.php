<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Bootstrap;

use function array_merge;
use function array_values;
use function class_exists;
use function file_exists;

class RegisterProviders extends \Hypervel\Foundation\Bootstrap\RegisterProviders
{
    /**
     * Merge additional providers for Testbench.
     *
     * @internal
     *
     * @template TProviders of array<int, class-string>
     *
     * @param TProviders $providers
     * @return TProviders
     */
    public static function mergeAdditionalProvidersForTestbench(array $providers): array
    {
        if (static::$bootstrapProviderPath !== null && file_exists(static::$bootstrapProviderPath)) {
            $packageProviders = require static::$bootstrapProviderPath;

            foreach ($packageProviders as $index => $provider) {
                if (! class_exists($provider)) {
                    unset($packageProviders[$index]);
                }
            }
        }

        return tap(
            array_merge($providers, static::$merge, array_values($packageProviders ?? [])),
            static function (): void {
                static::$merge = [];
                static::$bootstrapProviderPath = null;
            },
        );
    }
}
