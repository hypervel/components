<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Closure;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use SplQueue;

use function array_fill_keys;
use function array_key_exists;
use function array_pop;
use function array_reverse;
use function array_unshift;

class SchemaTypeResolver
{
    /**
     * Resolve root references within one configured source.
     */
    public function __construct(private readonly ReferenceResolver $references)
    {
    }

    /**
     * Calculate complete kind sets without expanding shared reference paths.
     *
     * @param Closure(SourceTarget, bool): (null|list<string>|Schema) $describe
     * @param array<string, null|list<string>> $resolved
     * @return array<string, null|list<string>>
     */
    public function resolve(SourceTarget $source, bool $inline, Closure $describe, array $resolved): array
    {
        $nodes = [];
        $dependents = [];
        $order = [];
        $pending = [[$source, $inline, false]];

        while ($pending !== []) {
            [$source, $inline, $complete] = array_pop($pending);
            $key = self::key($source, $inline);

            if ($complete) {
                $order[] = $key;

                continue;
            }

            if (array_key_exists($key, $resolved) || isset($nodes[$key])) {
                continue;
            }

            $description = $describe($source, $inline);
            $node = ['types' => null, 'allOf' => [], 'alternatives' => []];
            $children = [];

            if ($description instanceof Schema) {
                $node['types'] = $description->never ? [] : $description->types;
                $conjunction = $description->composition['allOf'] ?? [];

                if ($description->reference !== null) {
                    array_unshift($conjunction, $this->references->resolve($description->reference, ReferenceKind::Schema));
                }

                foreach ($conjunction as $child) {
                    $node['allOf'][] = self::key($child, false);
                    $children[] = $child;
                }

                foreach (['anyOf', 'oneOf'] as $kind) {
                    if (! isset($description->composition[$kind])) {
                        continue;
                    }

                    $group = [];

                    foreach ($description->composition[$kind] as $child) {
                        $group[] = self::key($child, false);
                        $children[] = $child;
                    }

                    $node['alternatives'][] = $group;
                }
            } else {
                $node['types'] = $description;
            }

            $nodes[$key] = $node;
            $pending[] = [$source, $inline, true];

            foreach (array_reverse($children) as $child) {
                $dependents[self::key($child, false)][$key] = true;
                $pending[] = [$child, false, false];
            }
        }

        // Start unconstrained so cycles narrow to complete kind sets before they are cached.
        $values = array_fill_keys($order, null);
        $enqueued = array_fill_keys($order, true);
        $queue = new SplQueue;

        foreach ($order as $key) {
            $queue->enqueue($key);
        }

        while (! $queue->isEmpty()) {
            $key = $queue->dequeue();
            unset($enqueued[$key]);
            $node = $nodes[$key];
            $types = SchemaTypes::normalize($node['types']);

            foreach ($node['allOf'] as $child) {
                $types = SchemaTypes::intersect($types, array_key_exists($child, $values) ? $values[$child] : $resolved[$child]);
            }

            foreach ($node['alternatives'] as $group) {
                $alternatives = [];

                foreach ($group as $child) {
                    $alternatives = SchemaTypes::union($alternatives, array_key_exists($child, $values) ? $values[$child] : $resolved[$child]);
                }

                $types = SchemaTypes::intersect($types, $alternatives);
            }

            if ($types === $values[$key]) {
                continue;
            }

            $values[$key] = $types;

            foreach ($dependents[$key] ?? [] as $parent => $_) {
                if (! isset($enqueued[$parent])) {
                    $queue->enqueue($parent);
                    $enqueued[$parent] = true;
                }
            }
        }

        return $values;
    }

    /**
     * Keep inline Swagger values separate from ordinary schema interpretation.
     */
    public static function key(SourceTarget $source, bool $inline): string
    {
        return ($inline ? 'inline:' : 'schema:') . $source->address->key();
    }
}
