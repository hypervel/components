<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Cache;

interface CanPruneStaleTags
{
    public function supportsTags(): bool;

    /** @return array<string, int> */
    public function flushStaleTags(): array;
}
