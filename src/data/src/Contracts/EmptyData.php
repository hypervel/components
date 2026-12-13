<?php

declare(strict_types=1);

namespace Hypervel\Data\Contracts;

interface EmptyData
{
    /**
     * Create an empty representation of the data object.
     *
     * @param array<string, mixed> $extra
     * @param null|array<int, array-key> $except
     * @param null|array<int, array-key> $only
     * @return array<array-key, mixed>
     */
    public static function empty(
        array $extra = [],
        mixed $replaceNullValuesWith = null,
        ?array $except = null,
        ?array $only = null,
    ): array;
}
