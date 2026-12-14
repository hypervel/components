<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use InvalidArgumentException;

use function in_array;
use function rawurlencode;

trait EncodesResourceIds
{
    /**
     * Encode the given provider resource ID as a single URL path segment.
     *
     * @throws InvalidArgumentException
     */
    protected function resourceId(string $id): string
    {
        if (in_array($id, ['', '.', '..'], true)) {
            throw new InvalidArgumentException("[{$id}] is not a valid provider resource ID.");
        }

        return rawurlencode($id);
    }
}
