<?php

declare(strict_types=1);

namespace Hypervel\Database\Concerns;

use function array_map;
use function is_string;
use function preg_match_all;
use function trim;

trait ParsesSearchPath
{
    /**
     * Parse the Postgres "search_path" configuration value into an array.
     *
     * @param null|array<array-key, string>|string $searchPath
     * @return array<array-key, string>
     */
    protected function parseSearchPath(string|array|null $searchPath): array
    {
        if (is_string($searchPath)) {
            preg_match_all('/[^\s,"\']+/', $searchPath, $matches);

            $searchPath = $matches[0];
        }

        return array_map(function ($schema) {
            return trim($schema, '\'"');
        }, $searchPath ?? []);
    }
}
