<?php

declare(strict_types=1);

namespace Hypervel\Support;

use function explode;
use function str_contains;

/** @internal */
class SensitiveFields
{
    /**
     * Bare names match at every depth. Dotted paths start at the root.
     *
     * @param array{names: array<array-key, true>, paths: array<array-key, array<array-key, mixed>|true>} $rules
     * @param array<int, string> $fields
     * @return array{names: array<array-key, true>, paths: array<array-key, array<array-key, mixed>|true>}
     */
    public static function add(array $rules, array $fields): array
    {
        foreach ($fields as $field) {
            if (! str_contains($field, '.')) {
                $rules['names'][$field] = true;
                continue;
            }

            // A literal dotted key and its nested path can both occur in one payload.
            $rules['paths'][$field] = true;
            $branch = &$rules['paths'];
            foreach (explode('.', $field) as $segment) {
                $branch = &$branch[$segment];
                if ($branch === true) {
                    break;
                }
            }
            $branch = true;
            unset($branch);
        }

        return $rules;
    }
}
