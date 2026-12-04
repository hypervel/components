<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support;

use InvalidArgumentException;

class RelativePathValidator
{
    /**
     * Validate and normalize a root-relative redirect path.
     */
    public function validate(?string $path): string
    {
        $path ??= '/';

        if (
            $path === ''
            || ! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            throw new InvalidArgumentException(
                'The return path must begin with exactly one slash and contain no backslashes or control characters.',
            );
        }

        return $path;
    }
}
