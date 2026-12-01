<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Facades;

use Closure;
use Hypervel\JmesPath\Factory;
use Hypervel\Support\Facades\Facade;

/**
 * @method static \Hypervel\JmesPath\Expression compile(string $source, null|\Hypervel\JmesPath\ExpressionLimits $limits = null, bool $associative = false)
 * @method static void extend(string $name, array<int, string> $arguments, Closure $callback)
 * @method static \Hypervel\JmesPath\ExpressionFunctions functions()
 * @method static \Hypervel\JmesPath\Expression restore(string $source, array<string, mixed> $ast, bool $associative = false)
 * @method static mixed search(string $expression, mixed $data, null|int $workUnits = null, bool $associative = false)
 * @method static array<int, string> validate(string $source, null|\Hypervel\JmesPath\ExpressionLimits $limits = null, bool $associative = false)
 *
 * @see \Hypervel\JmesPath\Factory
 */
class JmesPath extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return Factory::class;
    }
}
