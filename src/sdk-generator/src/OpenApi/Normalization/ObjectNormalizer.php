<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Closure;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\ObjectShape;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_fill_keys;
use function array_intersect_key;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_values;
use function ksort;
use function sort;

class ObjectNormalizer
{
    /**
     * Combine object branches without moving their additional-property boundaries.
     *
     * @param list<Schema> $branches
     * @param Closure(list<SourceTarget>): bool $excludeProperty
     * @param null|list<string> $only
     * @param array<array-key, SourcePointer> $additionalRequired
     * @param null|Closure(list<SourceTarget>): bool $forbidsValue
     */
    public function normalize(array $branches, Closure $excludeProperty, ?array $only = null, array $additionalRequired = [], ?Closure $forbidsValue = null): ObjectShape
    {
        $declared = [];
        $required = [];

        foreach ($branches as $branch) {
            foreach ($branch->properties as $name => $property) {
                $declared[$name][] = $property;
            }

            foreach ($branch->required as $index => $name) {
                $required[$name] ??= $branch->rawSource->get('required')?->get($index)?->node->location
                    ?? $branch->rawSource->node->location->child('required')->child($index);
            }
        }

        $required += $additionalRequired;
        $names = array_fill_keys($only ?? [...array_keys($declared), ...array_keys($required)], true);
        $required = array_intersect_key($required, $names);
        ksort($names, SORT_STRING);
        $properties = [];
        $excluded = [];
        $directionExcluded = [];
        $warnings = [];

        foreach ($names as $name => $_) {
            $constraints = [];
            $restrictions = [];
            $explicitlyForbidden = false;

            foreach ($branches as $branch) {
                $property = $branch->properties[$name] ?? null;
                $constraint = $property ?? $branch->additionalProperties;

                if (Schema::booleanValue($constraint) === false) {
                    $explicitlyForbidden = $explicitlyForbidden || $property !== null;
                    $restrictions[] = $property?->node->location
                        ?? $branch->rawSource->get('additionalProperties')?->node->location
                        ?? $branch->rawSource->node->location;
                } elseif ($constraint instanceof SourceTarget) {
                    $constraints[] = $constraint;
                }
            }

            if (isset($declared[$name]) && ($restrictions === [] || isset($required[$name])) && $excludeProperty($declared[$name])) {
                unset($required[$name]);
                $excluded[] = (string) $name;
                $directionExcluded[] = (string) $name;

                continue;
            }

            $constraints = $this->constraints($constraints);

            if ($restrictions === [] && $constraints !== [] && $forbidsValue !== null && $forbidsValue($constraints)) {
                $restrictions[] = $constraints[array_key_last($constraints)]->node->location;
            }

            if ($restrictions !== []) {
                $restriction = $restrictions[0];

                if (isset($required[$name])) {
                    throw new InvalidOpenApiException(
                        "Required property [{$name}] at [{$required[$name]}] is forbidden at [{$restriction}]; the object has no possible value. Correct the source or use an exact type mapping.",
                        $restriction,
                    );
                }

                $excluded[] = (string) $name;

                if (! $explicitlyForbidden && isset($declared[$name])) {
                    $locations = array_map(static fn (SourceTarget $property): string => (string) $property->node->location, $declared[$name]);
                    sort($locations, SORT_STRING);
                    $restrictionLocations = array_map(static fn (SourcePointer $location): string => (string) $location, $restrictions);
                    sort($restrictionLocations, SORT_STRING);
                    $warnings[] = "Property [{$name}] declared at [{$locations[0]}] is excluded by [{$restrictionLocations[0]}] and has no generated slot.";
                }

                continue;
            }

            if (isset($declared[$name])) {
                $properties[$name] = $constraints;
            }
        }

        $requiredNames = array_map(strval(...), array_keys($required));
        sort($requiredNames, SORT_STRING);

        return new ObjectShape(
            // @phpstan-ignore argument.type (a declared property keeps its own schema as a constraint)
            $properties,
            $requiredNames,
            $this->additionalProperties($branches, $forbidsValue),
            $excluded,
            $directionExcluded,
            $warnings,
        );
    }

    /**
     * Intersect additional-property constraints unless a branch forbids them.
     *
     * @param list<Schema> $branches
     * @param null|Closure(list<SourceTarget>): bool $forbidsValue
     * @return false|list<SourceTarget>
     */
    private function additionalProperties(array $branches, ?Closure $forbidsValue): false|array
    {
        $constraints = [];

        foreach ($branches as $branch) {
            $constraint = $branch->additionalProperties;

            if (Schema::booleanValue($constraint) === false) {
                return false;
            }

            if ($constraint instanceof SourceTarget) {
                $constraints[] = $constraint;
            }
        }

        $constraints = $this->constraints($constraints);

        return $forbidsValue !== null && $forbidsValue($constraints) ? false : $constraints;
    }

    /**
     * Retain each intersecting schema once in stable source-address order.
     *
     * @param list<SourceTarget> $constraints
     * @return list<SourceTarget>
     */
    private function constraints(array $constraints): array
    {
        $unique = [];

        foreach ($constraints as $constraint) {
            $key = $constraint->node->location->source . "\0" . $constraint->address->key();
            $unique[$key] = $constraint;
        }

        ksort($unique, SORT_STRING);

        return array_values($unique);
    }
}
