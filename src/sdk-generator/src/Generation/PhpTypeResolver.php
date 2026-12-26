<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Generator;
use Hypervel\Data\Optional;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledResponse;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseSet;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaPath;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Psr\Http\Message\StreamInterface;
use SimpleXMLElement;

use function array_diff;
use function array_intersect;
use function array_pop;
use function array_push;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function ksort;

class PhpTypeResolver
{
    /** @var array<string, SchemaNode> */
    private array $nodes = [];

    /** @var array<string, string> */
    private array $enumClasses = [];

    /** @var array<string, PhpType> */
    private array $resolved = [];

    /** @var array<string, list<ScalarConversion>> */
    private array $conversions = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /**
     * Resolve signatures from the same declarations and converters used by wire generation.
     */
    public function __construct(
        SdkModel $model,
        private readonly SchemaClassRegistry $classes,
        private readonly ScalarConversionResolver $scalars,
    ) {
        foreach ($model->sources as $api) {
            $this->nodes += $api->schemas;
        }

        foreach ($this->nodes as $key => $node) {
            if ($node->enum?->backingType !== null) {
                // @phpstan-ignore property.nonObject (a class is declared for every backed enum)
                $this->enumClasses[$key] = $classes->get($node->composition->use)->className;
            }
        }
    }

    /**
     * Resolve one complete value type without expanding recursive DTO properties.
     */
    public function resolve(?SchemaUse $use): PhpType
    {
        if ($use === null) {
            return new PhpType('mixed');
        }

        $key = $use->key();

        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }

        if (isset($this->resolving[$key])) {
            throw new GenerationException("Recursive collection type at [{$use->source->node->location}] cannot be represented by a finite PHP type. Configure an exact type mapping.");
        }

        $this->resolving[$key] = true;

        try {
            return $this->resolved[$key] = $this->value($this->nodes[$key]);
        } finally {
            unset($this->resolving[$key]);
        }
    }

    /**
     * Add the absence representation without widening the property's wire nullability.
     */
    public function property(SchemaUse $use, bool $required): PhpType
    {
        $type = $this->resolve($use);

        return $required ? $type : PhpType::union(
            $type,
            new PhpType($use->direction === SchemaDirection::Input ? Optional::class : 'null'),
        );
    }

    /**
     * Resolve an extracted response value, including a mapped schemaless leaf.
     */
    public function path(SchemaPath $path): PhpType
    {
        return $path->schema !== null ? $this->resolve($path->schema)
            : new PhpType($path->opaqueType instanceof ExternalTypeMapping ? $path->opaqueType->class : ($path->opaqueType ?? 'mixed'));
    }

    /**
     * Resolve the complete result shared by requests and resource methods.
     */
    public function response(ResponseSet $responses): PhpType
    {
        $types = [];

        foreach ($responses->branches as $response) {
            $types[] = $this->responseValue($response);

            if ($response->bodylessStatuses !== []) {
                $types[] = new PhpType('null');
            }
        }

        return PhpType::union(...$types);
    }

    /**
     * Resolve the body value before adding HTTP-owned no-content alternatives.
     */
    public function responseValue(CompiledResponse $response): PhpType
    {
        $value = $response->value;
        $item = $value->path === null ? new PhpType('mixed') : $this->path($value->path);

        return match ($value->decoder) {
            ResponseDecoder::None => new PhpType('null'),
            ResponseDecoder::Stream => new PhpType(StreamInterface::class),
            ResponseDecoder::Xml => new PhpType(SimpleXMLElement::class),
            ResponseDecoder::Text => $value->path?->schema === null && $value->path?->opaqueType === null ? new PhpType('string') : $item,
            ResponseDecoder::Json => $item,
            ResponseDecoder::JsonLines => new PhpType(Generator::class, '\Generator<int, ' . $item->doc . ', void, void>'),
        };
    }

    /**
     * Resolve the item union of a list or map without changing its container conversion.
     */
    public function items(SchemaUse $use): PhpType
    {
        if ($this->resolve($use)->native !== 'array') {
            throw new InvalidDefinitionException("Pagination items at [{$use->source->node->location}] must convert to a PHP array, not a DTO or another value. Map individual items instead of the whole collection.");
        }

        $pending = [$use];
        $seen = [];
        $types = [];

        while ($pending !== []) {
            $current = array_pop($pending);
            $key = $current->key();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $node = $this->nodes[$key];
            array_push($pending, ...$node->alternatives);

            if ($node->object !== null) {
                // @phpstan-ignore argument.type (an object that forbids additional properties gets a class, so a map never does)
                $types[] = $this->resolve(SchemaUse::fromConstraints($node->object->additionalProperties, $current->direction, $current->inline));
            }

            if ($node->array !== null) {
                $constraints = $node->array->prefixItems;

                if ($node->array->items !== false) {
                    $constraints[] = $node->array->items;
                }

                foreach ($constraints as $items) {
                    $types[] = $this->resolve(SchemaUse::fromConstraints($items, $current->direction, $current->inline));
                }
            }
        }

        return $types === [] ? new PhpType('never') : PhpType::union(...$types);
    }

    /**
     * Share conversion results only after this generation's enum names are final.
     *
     * @return list<ScalarConversion>
     */
    public function scalarConversions(SchemaUse $use): array
    {
        $key = $use->key();

        return $this->conversions[$key] ??= $this->scalars->resolve($this->nodes[$key], $this->nodes, $this->enumClasses);
    }

    /**
     * Share DTO alternatives by declaration while retaining each list's conversion identity.
     *
     * @return list<SchemaUse>
     */
    public function containerAlternatives(SchemaUse $use): array
    {
        $node = $this->nodes[$use->key()];
        $alternatives = [];

        if ($node->alternatives !== []) {
            foreach ($node->leaves($this->nodes) as $leaf) {
                $types = $leaf->types ?? [];

                if ($leaf->external === null && array_intersect(['object', 'array'], $types) !== []) {
                    $alternative = $leaf->composition->use;
                    $identity = in_array('array', $types, true)
                        ? $alternative->key()
                        : implode('|', array_diff(explode('|', $this->resolve($alternative)->native), ['null']));
                    $alternatives[$identity] ??= $alternative;
                }
            }
        }

        ksort($alternatives, SORT_STRING);

        return array_values($alternatives);
    }

    /**
     * Combine scalar converters, structural containers and discriminator cases.
     */
    private function value(SchemaNode $node): PhpType
    {
        $use = $node->composition->use;
        $types = [];

        foreach ($this->scalarConversions($use) as $conversion) {
            $types[] = $conversion->type;
        }

        foreach ($this->containerAlternatives($use) as $alternative) {
            $types[] = $this->resolve($alternative);
        }

        if ($node->external !== null || $node->enum !== null || $node->alternatives !== []) {
            return PhpType::union(...$types);
        }

        if ($node->object !== null) {
            $class = $this->classes->get($use);
            $types[] = $class === null
                // @phpstan-ignore argument.type (an object that forbids additional properties gets a class, so a map never does)
                ? PhpType::mapOf($this->resolve(SchemaUse::fromConstraints($node->object->additionalProperties, $use->direction, $use->inline)))
                : new PhpType($class->className);
        }

        if ($node->array !== null) {
            $prefix = [];

            foreach ($node->array->prefixItems as $constraints) {
                $prefix[] = $this->resolve(SchemaUse::fromConstraints($constraints, $use->direction, $use->inline));
            }

            $items = $node->array->items === false ? null
                : $this->resolve(SchemaUse::fromConstraints($node->array->items, $use->direction, $use->inline));
            $types[] = PhpType::tuple($prefix, $items);
        }

        foreach ($node->discriminators as $discriminator) {
            if ($discriminator->requirement?->group === null) {
                foreach ($discriminator->cases as $case) {
                    $types[] = $this->resolve($case);
                }
            }
        }

        return PhpType::union(...$types);
    }
}
