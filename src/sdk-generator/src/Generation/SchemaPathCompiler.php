<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidSchemaPathException;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaPath;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Normalization\ArrayNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;

use function array_diff;
use function array_values;
use function count;
use function in_array;
use function strtr;

class SchemaPathCompiler
{
    /**
     * Inspect source containers without applying policies to values that are never hydrated.
     */
    public function __construct(
        private readonly SchemaResolver $schemas,
        private readonly ObjectNormalizer $objects,
        private readonly ArrayNormalizer $arrays,
    ) {
    }

    /**
     * Compile literal extraction steps while retaining ordinary policy ownership at the leaf.
     *
     * @param list<int|string> $path
     */
    public function compile(SchemaUse $root, array $path): SchemaPath
    {
        if ($path === []) {
            return new SchemaPath([], [], $root);
        }

        $constraints = [$root->source, ...$root->constraints];
        $containers = [];
        $segments = [];
        $pointer = '';

        foreach ($path as $index => $segment) {
            [$branches, $types, $groups] = $this->schemas->probe($constraints, $index === 0 && $root->inline);
            $required = [];

            foreach ($branches as $key => $branch) {
                if ($branch->structuralKeywords !== [] || $groups[$key] === null) {
                    throw new InvalidSchemaPathException("Extraction path [{$pointer}] requires a known object or array without structural keywords or alternatives; correct the source or select the enclosing value instead.", $branch->rawSource->node->location);
                }

                foreach ($groups[$key] as $group) {
                    $required += $group->required();
                }
            }

            $kinds = array_values(array_diff($types ?? [], ['null']));
            $location = ($constraints[0] ?? $root->source)->node->location;

            if (count($kinds) !== 1 || ! in_array($kinds[0], ['object', 'array'], true)) {
                throw new InvalidSchemaPathException("Extraction path [{$pointer}] requires a known object or array container; a leaf type override cannot supply its structure.", $location);
            }

            $kind = $kinds[0];

            if ($kind === 'object') {
                $segment = (string) $segment;
                $shape = $this->objects->normalize(
                    array_values($branches),
                    fn (array $properties): bool => $this->schemas->isExcluded($properties, $root->direction),
                    only: [$segment],
                    additionalRequired: $required,
                );
                $constraints = in_array($segment, $shape->excluded, true)
                    ? false
                    : ($shape->properties[$segment] ?? $shape->additionalProperties);
            } else {
                if ((string) (int) $segment !== (string) $segment || (int) $segment < 0) {
                    throw new InvalidSchemaPathException("Extraction path [{$pointer}] requires a non-negative array index, received [{$segment}].", $location);
                }

                $segment = (int) $segment;
                $shape = $this->arrays->normalize(array_values($branches));
                $constraints = $shape->prefixItems[$segment] ?? $shape->items;
            }

            $pointer .= '/' . strtr((string) $segment, ['~' => '~0', '/' => '~1']);

            if ($constraints === false) {
                throw new InvalidSchemaPathException("Extraction path [{$pointer}] selects a forbidden or direction-excluded value.", $location);
            }

            $segments[] = $segment;
            $containers[] = $kind;
        }

        $leaf = SchemaUse::fromConstraints($constraints, $root->direction, type: $root->type);

        if ($leaf === null && $root->type === null) {
            throw new InvalidSchemaPathException("Extraction path [{$pointer}] has no declared value schema; configure type() or correct the source with a patch.", $root->source->node->location);
        }

        return new SchemaPath($segments, $containers, $leaf, $leaf === null ? $root->type : null);
    }
}
