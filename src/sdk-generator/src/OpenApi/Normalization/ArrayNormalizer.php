<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Closure;
use Hypervel\SdkGenerator\OpenApi\Model\ArrayShape;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_map;
use function array_values;
use function count;
use function ksort;
use function max;

class ArrayNormalizer
{
    /**
     * Intersect each branch's positional or trailing rule before traversing item schemas.
     *
     * @param list<Schema> $branches
     * @param null|Closure(list<SourceTarget>): bool $forbidsValue
     */
    public function normalize(array $branches, ?Closure $forbidsValue = null): ArrayShape
    {
        $length = 0;

        foreach ($branches as $branch) {
            $length = max($length, count($branch->prefixItems));
        }

        $prefix = [];

        for ($index = 0; $index < $length; ++$index) {
            $constraints = [];

            foreach ($branches as $branch) {
                $constraints[] = $branch->prefixItems[$index] ?? $branch->items;
            }

            $items = $this->constraints($constraints);

            if ($items === false || ($forbidsValue !== null && $forbidsValue($items))) {
                return new ArrayShape($prefix, false);
            }

            $prefix[] = $items;
        }

        $items = $this->constraints(array_map(static fn (Schema $schema): bool|SourceTarget => $schema->items, $branches));

        return new ArrayShape($prefix, $items !== false && $forbidsValue !== null && $forbidsValue($items) ? false : $items);
    }

    /**
     * Keep each value constraint once, or stop at a forbidden position.
     *
     * @param list<bool|SourceTarget> $constraints
     * @return false|list<SourceTarget>
     */
    private function constraints(array $constraints): false|array
    {
        $sources = [];

        foreach ($constraints as $constraint) {
            if (Schema::booleanValue($constraint) === false) {
                return false;
            }

            if ($constraint instanceof SourceTarget) {
                $key = $constraint->node->location->source . "\0" . $constraint->address->key();
                $sources[$key] = $constraint;
            }
        }

        ksort($sources, SORT_STRING);

        return array_values($sources);
    }
}
