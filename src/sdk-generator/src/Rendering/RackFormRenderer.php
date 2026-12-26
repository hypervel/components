<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Generator;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\OpenApi\Model\ObjectShape;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Nette\PhpGenerator\ClassType;
use Nette\PhpGenerator\PhpNamespace;
use stdClass;

use function array_any;
use function array_diff;
use function array_intersect;
use function array_values;
use function count;
use function in_array;
use function serialize;

class RackFormRenderer
{
    /** @var array<string, string> */
    private array $methods = [];

    /**
     * Compile Rack field traversal without shipping schema metadata to the SDK.
     */
    public function __construct(
        private readonly GenerationContext $context,
        private readonly PhpNamespace $namespace,
        private readonly ClassType $class,
    ) {
    }

    /**
     * Encode an already serialized value, leading object rows with a required scalar.
     */
    public function pairs(?SchemaUse $use, string $name, string $value, string $pointer, bool $row = false, ?string $lead = null): string
    {
        $parameters = Imports::add($this->namespace, $this->context->model->definition->package->namespace . '\Support\Parameters');
        $node = $use === null ? null : $this->context->schema($use);

        if ($node !== null && array_any($node->composition->branches, static fn ($branch): bool => $branch->format === 'binary')) {
            throw new GenerationException("Rack forms cannot encode nested binary values at [{$use->source->node->location}]. Use a top-level file field.");
        }

        if ($row && $node?->array !== null) {
            throw new GenerationException("Rack forms cannot encode lists of lists at [{$use->source->node->location}]. Use JSON content.");
        }

        if ($node !== null && $node->alternatives !== [] && array_intersect($node->types ?? [], ['object', 'array']) !== []) {
            throw new GenerationException("Rack forms require one container shape at [{$use->source->node->location}]. Use JSON content for container alternatives.");
        }

        $lead = $row && $node?->object !== null ? ($lead ?? $this->lead([[$node->object, $node->composition->use]])) : null;

        if ($node === null || ($node->object === null && $node->array === null)) {
            $scalar = $node?->types !== null && $node->types !== []
                && array_diff($node->types, ['string', 'integer', 'number', 'boolean', 'null']) === [];

            return $row || $scalar
                ? "[[{$name}, {$parameters}::scalar({$value}, {$pointer})]]"
                : "{$parameters}::rackPairs({$name}, {$value}, {$pointer})";
        }

        $key = $use->key() . serialize([$row, $lead]);

        if (! isset($this->methods[$key])) {
            $methodName = 'encodeFormValue' . (count($this->methods) + 1);
            $this->methods[$key] = $methodName;
            $method = $this->class->addMethod($methodName)->setPrivate()->setStatic()
                ->setReturnType(Imports::add($this->namespace, Generator::class))
                ->addComment('Expand a serialized form value into Rack fields.')
                ->addComment('@return Generator<int, array{string, string}>');
            $method->addParameter('name')->setType('string');
            $method->addParameter('value')->setType('mixed');
            $method->addParameter('pointer')->setType('string');
            $body = '';

            if ($node->object !== null) {
                $object = Imports::add($this->namespace, stdClass::class);
                $body .= "if (\$value instanceof {$object}) {\n";

                if ($lead !== null) {
                    $literal = ValueRenderer::literal($lead);
                    $body .= "    yield [\$name . '[' . {$literal} . ']', {$parameters}::scalar(\$value->{{$literal}}, "
                        . ValueRenderer::pointer('$pointer', $lead) . ")];\n\n";
                }

                $body .= "    foreach (get_object_vars(\$value) as \$key => \$member) {\n";

                if ($lead !== null) {
                    $body .= '        if ((string) $key === ' . ValueRenderer::literal($lead) . ") {\n            continue;\n        }\n\n";
                }

                $body .= "        \$memberName = \$name . '[' . \$key . ']';\n"
                    . "        \$memberPointer = \$pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) \$key);\n";
                $additional = $node->object->additionalProperties;
                $child = $additional === false ? null : SchemaUse::fromConstraints($additional, $use->direction, $use->inline);
                $default = $this->pairs($child, '$memberName', '$member', '$memberPointer');
                $cases = '';

                foreach ($node->object->properties as $property => $constraints) {
                    if ((string) $property === $lead) {
                        continue;
                    }

                    $child = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
                    $expression = $this->pairs($child, '$memberName', '$member', '$memberPointer');

                    if ($expression !== $default) {
                        $cases .= '            ' . ValueRenderer::literal((string) $property) . " => {$expression},\n";
                    }
                }

                $body .= $cases === ''
                    ? "        yield from {$default};\n"
                    : "        yield from match ((string) \$key) {\n{$cases}            default => {$default},\n        };\n";
                $body .= "    }\n\n    return;\n}\n\n";
            }

            if ($node->array !== null) {
                $rows = [];

                foreach ([...$node->array->prefixItems, ...($node->array->items === false ? [] : [$node->array->items])] as $constraints) {
                    $child = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
                    $item = $child === null ? null : $this->context->schema($child);

                    if ($item?->object !== null) {
                        $rows[] = [$item->object, $item->composition->use];
                    }
                }

                $rowLead = $rows === [] ? null : $this->lead($rows);
                $body .= "if (is_array(\$value) && \$value !== []) {\n    foreach (\$value as \$index => \$member) {\n"
                    . "        \$memberName = \$name . '[]';\n        \$memberPointer = \$pointer . '/' . \$index;\n";
                $cases = '';

                foreach ($node->array->prefixItems as $index => $constraints) {
                    $child = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
                    $expression = $this->pairs($child, '$memberName', '$member', '$memberPointer', row: true, lead: $rowLead);
                    $cases .= "            {$index} => {$expression},\n";
                }

                $items = $node->array->items;
                $child = $items === false ? null : SchemaUse::fromConstraints($items, $use->direction, $use->inline);
                $expression = $this->pairs($child, '$memberName', '$member', '$memberPointer', row: true, lead: $rowLead);
                $body .= $cases === ''
                    ? "        yield from {$expression};\n"
                    : "        yield from match (\$index) {\n{$cases}            default => {$expression},\n        };\n";
                $body .= "    }\n\n    return;\n}\n\n";
            }

            $body .= "yield from {$parameters}::rackPairs(\$name, \$value, \$pointer);";
            $method->setBody($body);
        }

        return 'self::' . $this->methods[$key] . "({$name}, {$value}, {$pointer})";
    }

    /**
     * Require a present scalar key so Rack starts a new object for each row.
     *
     * @param non-empty-list<array{ObjectShape, SchemaUse}> $rows each row's object shape and schema use
     */
    private function lead(array $rows): string
    {
        $common = null;

        foreach ($rows as [$shape, $use]) {
            $candidates = [];

            foreach ($shape->properties as $name => $constraints) {
                if (! in_array((string) $name, $shape->required, true)) {
                    continue;
                }

                $child = SchemaUse::fromConstraints($constraints, $use->direction, $use->inline);
                $types = $this->context->schema($child)->types;

                if ($types !== null && $types !== [] && array_diff($types, ['string', 'integer', 'number', 'boolean', 'null']) === []) {
                    $candidates[] = (string) $name;
                }
            }

            $common = $common === null ? $candidates : array_values(array_intersect($common, $candidates));
        }

        if ($common !== []) {
            return $common[0];
        }

        throw new GenerationException("Rack object rows at [{$rows[0][1]->source->node->location}] require a common required scalar property. Use JSON content.");
    }
}
