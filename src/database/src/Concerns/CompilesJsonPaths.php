<?php

declare(strict_types=1);

namespace Hypervel\Database\Concerns;

use Hypervel\Support\Str;
use RuntimeException;

use function count;
use function explode;
use function implode;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;

trait CompilesJsonPaths
{
    /**
     * Split the given JSON selector into the field and the optional path and wrap them separately.
     *
     * @return array{string, string}
     */
    protected function wrapJsonFieldAndPath(string $column): array
    {
        $parts = explode('->', $column, 2);

        $field = $this->wrap($parts[0]);

        $path = count($parts) > 1 ? ', ' . $this->wrapJsonPath($parts[1], '->') : '';

        return [$field, $path];
    }

    /**
     * Wrap the given JSON path.
     *
     * @param non-empty-string $delimiter
     */
    protected function wrapJsonPath(string $value, string $delimiter = '->'): string
    {
        if (str_contains($value, "'")) {
            $value = preg_replace("/([\\\\]+)?\\'/", "'", $value) ?? throw new RuntimeException(preg_last_error_msg());
        }

        $segments = explode($delimiter, $value);

        foreach ($segments as $key => $segment) {
            $segments[$key] = $this->wrapJsonPathSegment($segment);
        }

        $jsonPath = implode('.', $segments);

        return $this->quoteString('$' . (str_starts_with($jsonPath, '[') ? '' : '.') . $jsonPath);
    }

    /**
     * Wrap the given JSON path segment.
     */
    protected function wrapJsonPathSegment(string $segment): string
    {
        if (str_ends_with($segment, ']') && preg_match('/(\[[^\]]+\])+$/', $segment, $parts)) {
            $key = Str::beforeLast($segment, $parts[0]);

            if ($key !== '') {
                return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $key) . '"' . $parts[0];
            }

            return $parts[0];
        }

        return '"' . str_replace(['\\', '"'], ['\\\\', '\"'], $segment) . '"';
    }
}
