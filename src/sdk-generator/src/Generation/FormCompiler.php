<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledForm;
use Hypervel\SdkGenerator\OpenApi\Model\Encoding;
use Hypervel\SdkGenerator\OpenApi\Model\FormField;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\MediaSelection;
use Hypervel\SdkGenerator\OpenApi\Model\RequestBody;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;

use function array_diff;
use function array_intersect_key;
use function array_key_last;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function ksort;
use function reset;
use function sort;
use function str_ends_with;

class FormCompiler
{
    /**
     * Share source membership and field media defaults across form encodings.
     */
    public function __construct(
        private readonly FormSchemaCompiler $schemas,
        private readonly FormContentTypeResolver $contentTypes,
        private readonly SchemaResolver $sourceSchemas,
        private readonly SchemaCompositionResolver $compositions,
        private readonly bool $rackForms = false,
    ) {
    }

    /**
     * Compile named form fields without synthesizing a Swagger object schema.
     *
     * @param MediaSelection&object{content: MediaContent} $media
     */
    public function compile(RequestBody $body, MediaSelection $media): CompiledForm
    {
        $fields = [];
        $required = [];
        $declarations = [];

        if ($body->fields !== []) {
            foreach ($body->fields as $parameter) {
                $declarations[$parameter->name] = $parameter->declaration;
                // @phpstan-ignore argument.type (a Swagger form parameter is its own schema)
                $use = new SchemaUse($parameter->schema, SchemaDirection::Input, inline: true);

                if ($use->source->get('type')?->node->value === 'file') {
                    $fields[$parameter->name] = new FormField(ValueCodec::Raw, $use, [MediaType::parse('application/octet-stream')], ['string']);
                } else {
                    $fields[$parameter->name] = new FormField(
                        ValueCodec::Style,
                        $use,
                        [],
                        $this->sourceTypes($use),
                        'form',
                        $parameter->collectionFormat === 'multi',
                        collectionFormat: $parameter->collectionFormat,
                    );
                }

                if ($parameter->required) {
                    $required[] = $parameter->name;
                }
            }

            ksort($fields, SORT_STRING);
            sort($required, SORT_STRING);

            return new CompiledForm($fields, $required, null, $declarations);
        }

        $form = $this->schemas->compile($media->content, $media->type);
        $excluded = $form->shape->excluded;
        $warnings = $form->shape->warnings;

        foreach ($form->shape->properties as $name => $constraints) {
            $field = $this->field(
                SchemaUse::fromConstraints($constraints, SchemaDirection::Input),
                $form->encodings[$name] ?? null,
            );

            if ($field === null) {
                $restriction = $constraints[array_key_last($constraints)]->node->location;

                if (in_array((string) $name, $form->shape->required, true)) {
                    throw new InvalidOpenApiException("Required form field [{$name}] in [{$form->primary->rawSource->node->location}] has incompatible value constraints.", $restriction);
                }

                $excluded[] = (string) $name;
                $warnings[] = "Form field [{$name}] declared at [{$form->declarations[$name]->node->location}] is excluded by incompatible value constraints at [{$restriction}] and has no generated slot.";

                continue;
            }

            $fields[$name] = $field;
        }

        $additional = $form->shape->additionalProperties === false
            ? null
            : $this->field(SchemaUse::fromConstraints($form->shape->additionalProperties, SchemaDirection::Input));

        if ($additional === null && ($missing = array_diff($form->shape->required, array_keys($fields))) !== []) {
            throw new InvalidOpenApiException('Required form field [' . reset($missing) . '] has no permitted additional value.', $form->primary->rawSource->node->location);
        }

        sort($excluded, SORT_STRING);

        return new CompiledForm($fields, $form->shape->required, $additional, array_intersect_key($form->declarations, $fields), $excluded, $warnings, $form->presenceGroups, $form->primary);
    }

    /**
     * Check field codecs against completed wire shapes without reinterpreting source metadata.
     *
     * @param array<string, SchemaNode> $nodes
     */
    public function validate(CompiledForm $form, array $nodes): void
    {
        $fields = array_values($form->fields);

        if ($form->additionalFields !== null) {
            $fields[] = $form->additionalFields;
        }

        foreach ($fields as $field) {
            if ($field->codec === ValueCodec::Raw || $field->schema === null) {
                continue;
            }

            $allowed = match (true) {
                $field->codec === ValueCodec::Text => ['array', 'null', 'boolean', 'integer', 'number', 'string'],
                $field->codec === ValueCodec::Style && $field->style === 'deepObject' => ['object'],
                $field->codec === ValueCodec::Style && in_array($field->style, ['spaceDelimited', 'pipeDelimited'], true) => ['array', 'object'],
                default => null,
            };

            if ($allowed === null) {
                continue;
            }

            $node = $nodes[$field->schema->key()];
            $encoding = $field->style ?? 'text/plain';
            $this->validateKinds($node, $allowed, $encoding);

            if ($field->codec !== ValueCodec::Text || $node->array === null) {
                continue;
            }

            $items = $node->array->prefixItems;

            if ($node->array->items !== false) {
                $items[] = $node->array->items;
            }

            foreach ($items as $constraints) {
                $use = SchemaUse::fromConstraints($constraints, SchemaDirection::Input, $node->composition->use->inline);

                if ($use !== null) {
                    $this->validateKinds($nodes[$use->key()], ['null', 'boolean', 'integer', 'number', 'string'], $encoding);
                }
            }
        }
    }

    /**
     * Reject a known wire shape that the selected field encoder cannot represent.
     *
     * @param list<string> $allowed
     */
    private function validateKinds(SchemaNode $node, array $allowed, string $encoding): void
    {
        $types = $node->types;

        if ($types !== null && array_diff($types, $allowed) !== []) {
            throw new InvalidDefinitionException("Form value at [{$node->composition->use->source->node->location}] has types incompatible with [{$encoding}]; select a compatible encoding or type mapping.");
        }
    }

    /**
     * Select a field codec while retaining ordinary graph uses for converted values.
     */
    private function field(?SchemaUse $use, ?Encoding $encoding = null): ?FormField
    {
        if ($encoding?->style !== null) {
            if ($this->forbidsValue($use)) {
                return null;
            }

            return new FormField(
                ValueCodec::Style,
                $use,
                [],
                $this->sourceTypes($use),
                $encoding->style,
                $encoding->explode,
                $encoding->allowReserved,
                headers: $encoding->headers,
            );
        }

        if ($this->rackForms && ($encoding === null || $encoding->contentTypes === []) && $this->sourceTypes($use) === null) {
            return new FormField(ValueCodec::Rack, $use, [], null, headers: $encoding->headers ?? []);
        }

        $types = $encoding->contentTypes ?? [];

        if ($types === []) {
            $default = $this->contentTypes->resolve($use);

            if ($default === null) {
                /** @var SchemaUse $use */
                if ($this->forbidsValue($use)) {
                    return null;
                }

                throw new InvalidOpenApiException('This field has no source-defined default media type; declare its encoding contentType explicitly.', $use->source->node->location);
            }

            $types = [$default];
        }

        $type = count($types) === 1 ? $types[0] : null;
        $codec = match (true) {
            $type === null, $type->isRange() => ValueCodec::Raw,
            $type->subtype === 'json', str_ends_with($type->subtype, '+json') => ValueCodec::Json,
            $type->type === 'text' && $type->subtype === 'plain' => ValueCodec::Text,
            default => ValueCodec::Raw,
        };

        if ($codec !== ValueCodec::Raw && $this->forbidsValue($use)) {
            return null;
        }

        if ($this->rackForms && $codec !== ValueCodec::Raw && ($encoding === null || $encoding->contentTypes === [])) {
            return new FormField(ValueCodec::Rack, $use, [], $this->sourceTypes($use), headers: $encoding->headers ?? []);
        }

        return new FormField($codec, $use, $types, $this->sourceTypes($use), headers: $encoding->headers ?? []);
    }

    /**
     * Determine whether the field's effective constraints permit a value.
     */
    private function forbidsValue(?SchemaUse $use): bool
    {
        return $use !== null && $this->compositions->forbidsValue([$use->source, ...$use->constraints], $use->inline);
    }

    /**
     * Retain source container kinds for repeated fields without inspecting their children.
     *
     * @return null|list<string>
     */
    private function sourceTypes(?SchemaUse $use): ?array
    {
        if ($use === null) {
            return null;
        }

        [, $types] = $this->sourceSchemas->probe([$use->source, ...$use->constraints], $use->inline, outer: true);

        return $types;
    }
}
