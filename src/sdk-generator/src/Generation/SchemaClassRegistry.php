<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\OpenApi\Model\BodyEncoder;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledForm;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledRequestBody;
use Hypervel\SdkGenerator\OpenApi\Model\FormField;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\Rendering\Description;
use Hypervel\SdkGenerator\Rendering\SchemaDocumentation;

use function array_any;
use function array_filter;
use function array_key_first;
use function array_map;
use function array_push;
use function array_values;
use function compact;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function ksort;
use function serialize;
use function sort;
use function spl_object_id;
use function str_starts_with;
use function strtolower;

class SchemaClassRegistry
{
    /** @var array<string, SchemaClass> */
    private array $classes = [];

    /** @var array<string, string> */
    private array $assignments = [];

    /** @var array<string, FormClass> */
    private array $forms = [];

    /** @var array<int, string> */
    private array $formAssignments = [];

    /**
     * Allocate schema declarations after comparing their effective directional contracts.
     */
    public function __construct(
        SdkModel $model,
        NameResolver $naming,
        ScalarConversionResolver $scalars,
        ExtensionMerger $extensions,
    ) {
        $schemas = new SchemaNameResolver($naming);
        $names = $schemas->resolve($model);
        $comparator = new SchemaComparator($model, $naming, $schemas, $scalars, $names);
        $nodes = [];
        $ordinary = [];

        foreach ($model->sources as $api) {
            $nodes += $api->schemas;

            foreach ($api->operations as $operation) {
                foreach ($operation->schemaUses() as $use) {
                    $ordinary[$use->key()] = true;
                }
            }
        }

        ksort($nodes, SORT_STRING);
        $buckets = [];
        $contexts = [];

        foreach ($nodes as $key => $node) {
            foreach ($node->valueChildren() as $child) {
                $ordinary[$child->key()] = true;
            }

            $cases = $node->alternatives;

            foreach ($node->discriminators as $discriminator) {
                if ($discriminator->requirement?->group === null) {
                    array_push($cases, ...array_values($discriminator->cases));
                }
            }

            foreach ($cases as $case) {
                $contexts[$case->key()][$key] = true;
            }

            $kind = SchemaClass::kindFor($node);

            if ($kind === null) {
                continue;
            }

            $api = $model->sources[$node->composition->use->source->node->location->source];
            $primary = $schemas->primary($node, $api->registry);
            $base = $schemas->base($names[$key], $primary, $node->composition->use->constraints);
            $directory = $model->definition->sourcePath($primary->node->location->source, $kind === ArtifactKind::Enum ? 'Enums' : 'Data');
            $bucket = strtolower($directory . '/' . $base);
            $buckets[$bucket][] = [$node, $kind, $base, $directory];
        }

        $declarations = [];
        $counts = [];

        foreach ($buckets as $candidates) {
            $groups = [];

            foreach ($candidates as [$node, $kind, $base, $directory]) {
                foreach ($groups as $index => $group) {
                    if ($comparator->declarationsEquivalent($group['members'][0]->composition->use, $node->composition->use)) {
                        $group['members'][] = $node;
                        $groups[$index] = $group;

                        continue 2;
                    }
                }

                $groups[] = ['base' => $base, 'members' => [$node]];
            }

            foreach ($groups as ['base' => $base, 'members' => $members]) {
                $input = null;
                $output = null;

                foreach ($members as $member) {
                    $use = $member->composition->use;

                    if ($use->direction === SchemaDirection::Input) {
                        $input ??= $use;
                    } else {
                        $output ??= $use;
                    }
                }

                $suffix = $kind === ArtifactKind::Enum ? '' : ($output === null ? 'Input' : 'Data');
                $name = $base . $suffix;
                $countKey = strtolower($directory . '/' . $name);
                $counts[$countKey] = ($counts[$countKey] ?? 0) + 1;
                $declarations[] = compact('kind', 'directory', 'base', 'suffix', 'name', 'countKey', 'members', 'input', 'output');
            }
        }

        foreach ($declarations as $declaration) {
            ['kind' => $kind, 'directory' => $directory, 'base' => $base, 'suffix' => $suffix, 'name' => $name, 'countKey' => $countKey,
                'members' => $members, 'input' => $input, 'output' => $output] = $declaration;

            if ($counts[$countKey] > 1 && ! array_any($members, static fn (SchemaNode $member): bool => isset($ordinary[$member->composition->use->key()]))) {
                $prefixes = [];

                foreach ($members as $member) {
                    foreach ($contexts[$member->composition->use->key()] ?? [] as $parent => $_) {
                        $owner = $nodes[$parent];
                        $api = $model->sources[$owner->composition->use->source->node->location->source];
                        $primary = $schemas->primary($owner, $api->registry);
                        $prefixes[$schemas->base($names[$parent], $primary, $owner->composition->use->constraints)] = true;
                    }
                }

                if ($prefixes !== []) {
                    ksort($prefixes, SORT_STRING);
                    $name = array_key_first($prefixes) . $base . $suffix;
                }
            }

            // Without an output use, every member is an input use.
            $node = $nodes[($output ?? $members[0]->composition->use)->key()];
            $api = $model->sources[$node->composition->use->source->node->location->source];
            $primary = $schemas->primary($node, $api->registry);
            $path = $directory . '/' . $name . '.php';
            $className = $model->definition->package->classForPath($path);
            $classKey = strtolower($className);

            if (isset($this->classes[$classKey])) {
                $previous = $this->classes[$classKey]->primary->node->location;

                throw new GenerationException("Schema class [{$className}] has different contracts at [{$previous}] and [{$primary->node->location}]. Configure distinct schema names or source-qualified naming overrides.");
            }

            $metadata = [];

            foreach ($members as $member) {
                $memberApi = $model->sources[$member->composition->use->source->node->location->source];
                $memberPrimary = $schemas->primary($member, $memberApi->registry);
                $source = $memberPrimary->node;
                $identity = $source->location->source . "\0" . $memberPrimary->address->key();
                $metadata[$identity] ??= is_array($source->value)
                    ? array_filter($source->value, static fn (int|string $name): bool => is_string($name) && str_starts_with($name, 'x-'), ARRAY_FILTER_USE_KEY)
                    : [];
                $this->assignments[$member->composition->use->key()] = $classKey;
            }

            $this->classes[$classKey] = new SchemaClass(
                $kind,
                $className,
                $path,
                $node,
                $primary,
                $input,
                $output,
                SchemaDocumentation::declaration($node, $primary),
                $extensions->merge(...array_values($metadata)),
                $kind === ArtifactKind::Data ? $schemas->properties($node, $names[$node->composition->use->key()]) : [],
            );
        }

        ksort($this->classes, SORT_STRING);
        $this->registerForms($model, $naming, $schemas, $comparator);
    }

    /**
     * Allocate form declarations by their encoding rather than their outer request settings.
     */
    private function registerForms(SdkModel $model, NameResolver $naming, SchemaNameResolver $schemas, SchemaComparator $comparator): void
    {
        $buckets = [];

        foreach ($model->sources as $api) {
            foreach ($api->operations as $operation) {
                $body = $operation->body;

                if ($body?->form === null) {
                    continue;
                }

                $form = $body->form;
                $primary = $form->primary->rawSource ?? $body->source->declaration;
                $owner = $operation->variant ?? $naming->operation($operation->source);
                $name = $api->registry->name($primary) ?? $owner . ' Body';
                $base = $schemas->base($name, $primary);
                $properties = [];
                $fieldDocumentation = [];
                $sensitive = [];

                foreach ($form->fields as $wireName => $field) {
                    $source = $form->declarations[$wireName]->node;
                    $property = $naming->property($name, (string) $wireName, $source);

                    if (in_array($property, $properties, true)) {
                        throw new GenerationException("Form property [{$property}] on [{$base}] collides at [{$source->location}]. Configure a property naming override.");
                    }

                    $properties[$wireName] = $property;

                    if ($field->codec === ValueCodec::Raw || $field->schema?->inline) {
                        $description = $source->get('description');
                        $fieldDocumentation[$wireName] = new SchemaDocumentation(
                            Description::normalize($description?->kind === SourceKind::String ? $description->string() : null),
                            $source->get('deprecated')?->value === true,
                        );
                        $secret = $source->get('format')?->value === 'password';
                    } else {
                        /** @var SchemaUse $schema A declared form field has a schema. */
                        $schema = $field->schema;
                        $node = $api->schemas[$schema->key()];
                        $declaration = $this->get($schema);
                        $fieldDocumentation[$wireName] = SchemaDocumentation::occurrence($node, $declaration->primary ?? $schema->source, $declaration !== null);
                        $secret = array_any($node->composition->branches, static fn (Schema $branch): bool => $branch->format === 'password');
                    }

                    if ($secret) {
                        $sensitive[] = (string) $wireName;
                    }
                }

                $documentation = new SchemaDocumentation(
                    Description::normalize($form->primary?->description),
                    $form->primary->deprecated ?? false,
                    SchemaDocumentation::presence($form->presenceGroups),
                );
                $fieldSignatures = array_map($this->fieldSignature(...), $form->fields);
                $signature = serialize([
                    $properties, $documentation, $fieldDocumentation, $sensitive,
                    $form->required, $form->excluded, $fieldSignatures,
                    $form->additionalFields === null ? null : $this->fieldSignature($form->additionalFields),
                ]);
                $directory = $model->definition->sourcePath($primary->node->location->source, 'Data');
                $bucket = strtolower($directory . '/' . $base);
                $family = $body->encoder->name;

                foreach ($buckets[$bucket][$family] ?? [] as $index => $group) {
                    if ($signature === $group['signature'] && $this->sameFormValues($form, $group['form'], $comparator)) {
                        $group['owners'][] = $owner;
                        $group['bodies'][] = $body;
                        $buckets[$bucket][$family][$index] = $group;

                        continue 2;
                    }
                }

                $buckets[$bucket][$family][] = compact('body', 'form', 'primary', 'base', 'directory', 'properties', 'documentation', 'fieldDocumentation', 'sensitive', 'signature')
                    + ['owners' => [$owner], 'bodies' => [$body]];
            }
        }

        foreach ($buckets as $families) {
            foreach ($families as $groups) {
                foreach ($groups as $group) {
                    $body = $group['body'];
                    $owners = $group['owners'];
                    sort($owners, SORT_STRING);
                    $suffix = count($families) === 1 ? '' : ($body->encoder === BodyEncoder::Multipart ? 'Multipart' : 'UrlEncoded');
                    $name = (count($groups) === 1 ? '' : $owners[0]) . $group['base'] . $suffix . 'Form';
                    $path = $group['directory'] . '/' . $name . '.php';
                    $className = $model->definition->package->classForPath($path);
                    $key = strtolower($className);

                    if (isset($this->forms[$key]) || isset($this->classes[$key])) {
                        $previous = ($this->forms[$key] ?? $this->classes[$key])->primary->node->location;

                        throw new GenerationException("Form class [{$className}] collides at [{$previous}] and [{$group['primary']->node->location}]. Configure distinct schema or operation names.");
                    }

                    $this->forms[$key] = new FormClass(
                        $className,
                        $path,
                        $body,
                        $group['primary'],
                        $group['properties'],
                        $group['documentation'],
                        $group['fieldDocumentation'],
                        $group['sensitive'],
                    );

                    foreach ($group['bodies'] as $assigned) {
                        $this->formAssignments[spl_object_id($assigned)] = $key;
                    }
                }
            }
        }

        ksort($this->forms, SORT_STRING);
    }

    /**
     * Compare field conversion independently of its source occurrence or enclosing body.
     */
    private function sameFormValues(CompiledForm $left, CompiledForm $right, SchemaComparator $comparator): bool
    {
        $fields = array_values($left->fields);
        $others = array_values($right->fields);

        if ($left->additionalFields !== null) {
            $fields[] = $left->additionalFields;
            $others[] = $right->additionalFields;
        }

        foreach ($fields as $index => $field) {
            // @phpstan-ignore property.nonObject (forms with the same signature have the same fields)
            if ($field->codec !== ValueCodec::Raw && ! $comparator->equivalent($field->schema, $others[$index]->schema)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Describe emitted field encoding without retaining unused header schemas or raw child graphs.
     *
     * @return list<mixed>
     */
    private function fieldSignature(FormField $field): array
    {
        $headers = [];

        foreach ($field->headers as $name => $header) {
            $headers[$name] = [$header->name, $header->required, Description::normalize($header->description)];
        }

        $type = count($field->contentTypes) === 1 && ! $field->contentTypes[0]->isRange() ? $field->contentTypes[0]->value : null;

        return [$field->codec->name, $field->types, $type, $field->style, $field->explode, $field->allowReserved, $field->collectionFormat, $headers];
    }

    /**
     * Return the form declaration assigned to a compiled request body.
     */
    public function form(CompiledRequestBody $body): FormClass
    {
        return $this->forms[$this->formAssignments[spl_object_id($body)]];
    }

    /**
     * Return form declarations in stable PHP-name order.
     *
     * @return list<FormClass>
     */
    public function forms(): array
    {
        return array_values($this->forms);
    }

    /**
     * Return the declaration assigned to a value, if that value needs a PHP class.
     */
    public function get(SchemaUse $use): ?SchemaClass
    {
        $class = $this->assignments[$use->key()] ?? null;

        return $class === null ? null : $this->classes[$class];
    }

    /**
     * Return declarations in stable, case-insensitive PHP-name order.
     *
     * @return list<SchemaClass>
     */
    public function all(): array
    {
        return array_values($this->classes);
    }
}
