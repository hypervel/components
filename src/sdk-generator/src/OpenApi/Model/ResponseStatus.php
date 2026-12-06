<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use function array_fill_keys;
use function array_filter;
use function array_values;
use function in_array;
use function intdiv;
use function sort;
use function str_ends_with;
use function str_starts_with;

readonly class ResponseStatus
{
    /**
     * Retain a selected status and the declarations it must not absorb.
     *
     * @param list<string> $excluded
     */
    public function __construct(public string $value, public array $excluded)
    {
    }

    /**
     * Preserve provider precedence even for declarations excluded from generation.
     *
     * @param list<int|string> $declarations
     */
    public static function from(string $value, array $declarations): self
    {
        $excluded = [];
        $declared = array_fill_keys($declarations, true);

        if ($value === 'default' || str_ends_with($value, 'XX')) {
            foreach ($declarations as $declaration) {
                $declaration = (string) $declaration;

                if ($declaration === 'default' || $declaration === $value || str_starts_with($declaration, '1')) {
                    continue;
                }

                if ($value === 'default') {
                    if (str_ends_with($declaration, 'XX') || ! isset($declared[$declaration[0] . 'XX'])) {
                        $excluded[] = $declaration;
                    }
                } elseif ($declaration[0] === $value[0] && ! str_ends_with($declaration, 'XX')) {
                    $excluded[] = $declaration;
                }
            }
        }

        sort($excluded, SORT_STRING);

        return new self($value, $excluded);
    }

    /**
     * Match a final response using the same exclusions emitted into the SDK.
     */
    public function matches(int $status): bool
    {
        if ($status < 200) {
            return false;
        }

        $exact = (string) $status;
        $range = intdiv($status, 100) . 'XX';

        return in_array($this->value, [$exact, $range, 'default'], true)
            && ! in_array($exact, $this->excluded, true)
            && ! in_array($range, $this->excluded, true);
    }

    /**
     * Identify HTTP bodyless statuses that can still reach this branch.
     *
     * @return list<int>
     */
    public function bodylessStatuses(): array
    {
        return array_values(array_filter([204, 205, 304], $this->matches(...)));
    }
}
