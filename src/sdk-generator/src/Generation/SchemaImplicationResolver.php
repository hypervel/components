<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypeResolver;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_fill_keys;
use function array_intersect_key;
use function array_map;
use function array_pop;
use function array_push;

class SchemaImplicationResolver
{
    /**
     * Inspect loaded schema wrappers without consuming child values or policy eligibility.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaResolver $schemas,
        private readonly TypeSelector $policies,
    ) {
    }

    /**
     * Prove structural membership from a fixed set of conjunction identities.
     *
     * @param list<SourceTarget> $queries
     * @param array<string, true> $known
     * @return array<string, true>
     */
    public function resolve(array $queries, array $known): array
    {
        $pending = $queries;
        $seen = [];
        $clauses = [];

        while ($pending !== []) {
            $source = array_pop($pending);
            $key = SchemaTypeResolver::key($source, false);

            if (isset($known[$key]) || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if (! $this->references->scope($source)->isSupported() || $this->policies->hasPolicy($source, $this->references)) {
                continue;
            }

            $schema = $this->schemas->resolve($source);

            if ($schema->hasLocalConstraints(fn (bool|SourceTarget $constraint): bool => $this->policies->isUnconstrained($constraint, $this->references))) {
                continue;
            }

            $conjunction = $schema->composition['allOf'] ?? [];

            if ($schema->reference !== null) {
                $target = $this->references->find($schema->reference, ReferenceKind::Schema);

                if ($target === null) {
                    continue;
                }

                $conjunction[] = $target;
            }

            $groups = array_map(static fn (SourceTarget $target): array => [$target], $conjunction);

            foreach (['anyOf', 'oneOf'] as $kind) {
                if (isset($schema->composition[$kind])) {
                    $groups[] = $schema->composition[$kind];
                }
            }

            $clauses[$key] = [];

            foreach ($groups as $group) {
                $clauses[$key][] = array_map(static fn (SourceTarget $target): string => SchemaTypeResolver::key($target, false), $group);
                array_push($pending, ...$group);
            }
        }

        $waiting = [];
        $dependents = [];
        $queue = [];

        foreach ($clauses as $key => $groups) {
            $waiting[$key] = [];

            foreach ($groups as $index => $members) {
                if (array_intersect_key($known, array_fill_keys($members, true)) !== []) {
                    continue;
                }

                $waiting[$key][$index] = true;

                foreach ($members as $member) {
                    $dependents[$member][$key][$index] = true;
                }
            }

            if ($waiting[$key] === []) {
                $queue[] = $key;
            }
        }

        // Only a proved dependency releases a clause; a cycle cannot prove itself.
        while ($queue !== []) {
            $key = array_pop($queue);
            $known[$key] = true;

            foreach ($dependents[$key] ?? [] as $parent => $groups) {
                foreach ($groups as $index => $_) {
                    if (isset($waiting[$parent][$index])) {
                        unset($waiting[$parent][$index]);

                        if ($waiting[$parent] === []) {
                            $queue[] = $parent;
                        }
                    }
                }
            }
        }

        return $known;
    }
}
