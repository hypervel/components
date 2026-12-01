<?php

declare(strict_types=1);

namespace Hypervel\JmesPath\Facades;

use Closure;
use Hypervel\JmesPath\Expression;
use Hypervel\JmesPath\ExpressionFunctions;
use Hypervel\JmesPath\ExpressionLimits;
use Hypervel\JmesPath\Factory;
use Hypervel\Support\Facades\Facade;

/**
 * @method static Expression compile(string $source, ExpressionLimits|null $limits = null, bool $associative = false)
 * @method static Expression restore(string $source, array $ast, bool $associative = false)
 * @method static mixed search(string $expression, mixed $data, int|null $workUnits = null, bool $associative = false)
 * @method static array validate(string $source, ExpressionLimits|null $limits = null, bool $associative = false)
 * @method static ExpressionFunctions functions()
 * @method static void extend(string $name, array $arguments, Closure $callback)
 *
 * @see Factory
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
