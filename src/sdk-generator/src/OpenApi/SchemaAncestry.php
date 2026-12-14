<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;

use function array_map;
use function array_pop;
use function array_values;
use function count;
use function implode;
use function ksort;
use function reset;
use function sort;

class SchemaAncestry
{
    private readonly SchemaRegistry $registry;

    /** @var array<string, list<array{target: SourceTarget, allOf: bool}>> */
    private array $parents = [];

    /** @var array<string, list<SourceTarget>> */
    private array $children = [];

    /** @var array<string, string> */
    private array $names = [];

    private bool $indexed = false;

    /**
     * Retain reference and allOf ancestry within one source and generation run.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaResolver $schemas,
    ) {
        $this->registry = $references->registry();
    }

    /**
     * Find the source identities already owned by a mapped schema.
     *
     * @return array<string, SourceTarget>
     */
    public function conjunction(SourceTarget $source): array
    {
        $this->load($source);
        $targets = [];
        $pending = [$source];

        while ($pending !== []) {
            $target = array_pop($pending);
            $key = $target->address->key();

            if (isset($targets[$key])) {
                continue;
            }

            $targets[$key] = $target;

            foreach ($this->parents[$key] as $parent) {
                $pending[] = $parent['target'];
            }
        }

        return $targets;
    }

    /**
     * Retain the referring root and its reference targets without ascending allOf.
     *
     * @return array<string, SourceTarget>
     */
    public function referenceChain(SourceTarget $source): array
    {
        $this->load($source);
        $targets = [];
        $pending = [$source];

        while ($pending !== []) {
            $target = array_pop($pending);
            $key = $target->address->key();

            if (isset($targets[$key])) {
                continue;
            }

            $targets[$key] = $target;

            foreach ($this->parents[$key] as $parent) {
                if (! $parent['allOf']) {
                    $pending[] = $parent['target'];
                }
            }
        }

        return $targets;
    }

    /**
     * Find the entry names accepted by a referencing root's concrete case.
     *
     * @return array<string, SourceTarget>
     */
    public function namedReferenceChain(SourceTarget $source): array
    {
        $targets = [];

        foreach ($this->referenceChain($source) as $target) {
            if (($name = $this->registry->name($target)) !== null) {
                $targets[$name] = $target;
            }
        }

        ksort($targets, SORT_STRING);

        return $targets;
    }

    /**
     * Select the single descendant that supersedes every other candidate.
     *
     * @param non-empty-list<SourceTarget> $candidates
     */
    public function mostSpecific(array $candidates): SourceTarget
    {
        $remaining = [];

        foreach ($candidates as $candidate) {
            $remaining[$candidate->address->key()] = $candidate;
        }

        foreach ($candidates as $candidate) {
            foreach ($this->conjunction($candidate) as $key => $ancestor) {
                if ($key !== $candidate->address->key()) {
                    unset($remaining[$key]);
                }
            }
        }

        if (count($remaining) !== 1) {
            $locations = array_map(static fn (SourceTarget $candidate): string => (string) $candidate->node->location, $candidates);
            sort($locations, SORT_STRING);

            throw new InvalidOpenApiException(
                'No unique most-specific schema exists among [' . implode('], [', $locations) . ']. Resolve competing or cyclic declarations with an exact type mapping or source correction.',
                $candidates[0]->node->location,
            );
        }

        return reset($remaining);
    }

    /**
     * Find named descendants without following property, item or union values.
     *
     * @return array<string, SourceTarget>
     */
    public function descendants(SourceTarget $source): array
    {
        $this->index();
        $descendants = [];
        $seen = [];
        $roots = $this->referenceChain($source);
        $pending = array_values($roots);

        while ($pending !== []) {
            $target = array_pop($pending);
            $key = $target->address->key();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if (! isset($roots[$key]) && isset($this->names[$key])) {
                $descendants[$this->names[$key]] = $target;
            }

            foreach ($this->children[$key] ?? [] as $child) {
                $pending[] = $child;
            }
        }

        ksort($descendants, SORT_STRING);

        return $descendants;
    }

    /**
     * Discover implicit candidates only when a selected discriminator needs them.
     */
    private function index(): void
    {
        if ($this->indexed) {
            return;
        }

        foreach ($this->registry->all() as $name => $target) {
            $this->names[$target->address->key()] = $name;
            $this->load($target);
        }

        $this->indexed = true;
    }

    /**
     * Store direct edges once instead of copying transitive parent lists per schema.
     */
    private function load(SourceTarget $source): void
    {
        $pending = [$source];

        while ($pending !== []) {
            $target = array_pop($pending);
            $key = $target->address->key();

            if (isset($this->parents[$key])) {
                continue;
            }

            $parents = [];

            if ($this->references->scope($target)->isSupported()) {
                $schema = $this->schemas->resolveOuter($target);

                if ($schema->reference !== null) {
                    $parents[] = ['target' => $this->references->resolve($schema->reference, ReferenceKind::Schema), 'allOf' => false];
                }

                foreach ($schema->composition['allOf'] ?? [] as $parent) {
                    $parents[] = ['target' => $parent, 'allOf' => true];
                }
            }

            $this->parents[$key] = $parents;

            foreach ($parents as $parent) {
                $this->children[$parent['target']->address->key()][] = $target;
                $pending[] = $parent['target'];
            }
        }
    }
}
