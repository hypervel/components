<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Generator;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;

use function array_pop;
use function array_reverse;

readonly class SchemaNode
{
    /**
     * Retain one effective use and its concrete or dispatching conversion shape.
     *
     * @param list<DiscriminatorCases> $discriminators
     * @param list<SchemaUse> $alternatives
     * @param null|list<string> $types
     */
    public function __construct(
        public SchemaComposition $composition,
        public ?ExternalTypeMapping $external,
        public ?ObjectShape $object,
        public ?ArrayShape $array,
        public array $discriminators,
        public array $alternatives,
        public ?array $types,
        public ?EnumShape $enum = null,
    ) {
    }

    /**
     * Visit concrete alternatives once without expanding their child values.
     *
     * @param array<string, self> $nodes
     * @return Generator<string, self>
     */
    public function leaves(array $nodes): Generator
    {
        $pending = [$this];
        $seen = [];

        while ($pending !== []) {
            $node = array_pop($pending);
            $key = $node->composition->use->key();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if ($node->alternatives === []) {
                yield $key => $node;
            } else {
                foreach (array_reverse($node->alternatives) as $alternative) {
                    $pending[] = $nodes[$alternative->key()];
                }
            }
        }
    }

    /**
     * Visit value children with fresh constraints and cases with their enclosing constraints.
     *
     * @return Generator<int|string, SchemaUse>
     */
    public function children(): Generator
    {
        if ($this->external !== null) {
            return;
        }

        foreach ($this->alternatives as $index => $alternative) {
            yield 'Alternative' . ($index + 1) => $alternative;
        }

        foreach ($this->discriminators as $discriminator) {
            if ($discriminator->requirement?->group === null) {
                yield from $discriminator->cases;
            }
        }

        yield from $this->valueChildren();
    }

    /**
     * Visit object members and array positions independently of same-value union cases.
     *
     * @return Generator<int|string, SchemaUse>
     */
    public function valueChildren(): Generator
    {
        $constraints = [];

        foreach ($this->object->properties ?? [] as $name => $sources) {
            $constraints[] = [$name, $sources];
        }

        if ($this->object !== null && $this->object->additionalProperties !== false) {
            $constraints[] = ['AdditionalValue', $this->object->additionalProperties];
        }

        foreach ($this->array->prefixItems ?? [] as $index => $sources) {
            $constraints[] = ['Item' . ($index + 1), $sources];
        }

        if ($this->array !== null && $this->array->items !== false) {
            $constraints[] = ['Item', $this->array->items];
        }

        foreach ($constraints as [$name, $sources]) {
            $child = SchemaUse::fromConstraints($sources, $this->composition->use->direction, $this->composition->use->inline);

            if ($child !== null) {
                yield $name => $child;
            }
        }
    }
}
