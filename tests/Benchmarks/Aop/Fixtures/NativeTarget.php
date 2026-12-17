<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Aop\Fixtures;

use function func_get_arg;
use function func_get_args;
use function func_num_args;

/**
 * The methods of Target with no aspect applied, for the cost of the calls themselves.
 */
class NativeTarget
{
    public function noArguments(): int
    {
        return 1;
    }

    public function threeArguments(int $first, string $second, ?array $third = null): int
    {
        return $first;
    }

    public function objectAndArray(object $event, array $options): array
    {
        return $options;
    }

    public function variadic(int $first, string ...$rest): int
    {
        return $first;
    }

    public function variadicReferences(int &...$values): int
    {
        return ++$values[0];
    }

    public function variadicArguments(int ...$values): array
    {
        return func_get_args();
    }

    public function byReference(int $value, array &$output): int
    {
        $output[] = $value;

        return $value;
    }

    public static function staticCall(int $first, int $second): string
    {
        return static::class;
    }

    public function argumentCount(int $first, int $second = 2): int
    {
        return func_num_args();
    }

    public function argumentValue(int $first, int $second, int $third = 3): int
    {
        return func_get_arg(1);
    }

    public function returnsNothing(int $value): void
    {
    }

    public function threeAspects(int $value): int
    {
        return $value;
    }
}
