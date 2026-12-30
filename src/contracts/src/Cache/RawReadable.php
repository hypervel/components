<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

use UnitEnum;

/**
 * Wrappers reading through a repository must preserve cached nulls and
 * refresh metadata. Plain stores already return raw values.
 *
 * @internal
 */
interface RawReadable
{
    public function getRaw(UnitEnum|string $key): mixed;

    /**
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    public function manyRaw(array $keys): array;
}
