<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache\Fixtures;

use Hypervel\Cache\ArrayStore;

class FailingWriteCoordinatorArrayStore extends ArrayStore
{
    /**
     * Report a failed write without storing the item.
     */
    public function put(string $key, mixed $value, ?int $seconds, ?array $tags = null): bool
    {
        return false;
    }
}
