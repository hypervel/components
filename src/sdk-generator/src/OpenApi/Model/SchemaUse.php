<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\OpenApi\SchemaTypes;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_map;
use function array_shift;
use function array_values;
use function ksort;
use function serialize;

readonly class SchemaUse
{
    /** @var list<SourceTarget> */
    public array $constraints;

    /** @var null|list<string> Wire kinds the decoder can supply. */
    public ?array $kinds;

    /**
     * Identify a directional schema use and any response-local type override.
     *
     * @param list<SourceTarget> $constraints additional schemas applied to the same value
     * @param null|list<string> $kinds
     */
    public function __construct(
        public SourceTarget $source,
        public SchemaDirection $direction,
        public bool $inline = false,
        public string|ExternalTypeMapping|null $type = null,
        array $constraints = [],
        ?array $kinds = null,
    ) {
        $this->kinds = SchemaTypes::normalize($kinds);
        $targets = [];

        foreach ($constraints as $constraint) {
            $key = serialize([$constraint->node->location->source, $constraint->address->key()]);
            $targets[$key] = $constraint;
        }

        if (! $inline) {
            unset($targets[serialize([$source->node->location->source, $source->address->key()])]);
        }

        ksort($targets, SORT_STRING);
        $this->constraints = array_values($targets);
    }

    /**
     * Identify a child value without inventing a source for an unconstrained default.
     *
     * @param list<SourceTarget> $constraints
     * @return ($constraints is non-empty-list ? self : null)
     */
    public static function fromConstraints(array $constraints, SchemaDirection $direction, bool $inline = false, string|ExternalTypeMapping|null $type = null): ?self
    {
        if ($constraints === []) {
            return null;
        }

        $source = array_shift($constraints);

        return new self($source, $direction, $inline, $type, $constraints);
    }

    /**
     * Keep source interpretation and local overrides distinct in the reachable graph.
     */
    public function key(): string
    {
        $type = $this->type instanceof ExternalTypeMapping
            ? [
                $this->type->class,
                $this->type->hydrator->class,
                $this->type->hydrator->name,
                $this->type->serializer->class,
                $this->type->serializer->name,
                $this->type->staticSerializer,
            ]
            : $this->type;

        return serialize([
            $this->source->node->location->source,
            $this->source->address->key(),
            $this->direction->value,
            $this->inline,
            $type,
            $this->kinds,
            array_map(static fn (SourceTarget $constraint): array => [
                $constraint->node->location->source,
                $constraint->address->key(),
            ], $this->constraints),
        ]);
    }
}
