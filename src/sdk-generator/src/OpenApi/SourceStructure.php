<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Generator;

use function in_array;
use function str_starts_with;

class SourceStructure
{
    private const array SCHEMA_MEMBERS = [
        'not' => ReferenceKind::Schema,
        'if' => ReferenceKind::Schema,
        'then' => ReferenceKind::Schema,
        'else' => ReferenceKind::Schema,
        'items' => ReferenceKind::Schema,
        'additionalProperties' => ReferenceKind::Schema,
        'unevaluatedProperties' => ReferenceKind::Schema,
        'propertyNames' => ReferenceKind::Schema,
        'contains' => ReferenceKind::Schema,
        'unevaluatedItems' => ReferenceKind::Schema,
        'contentSchema' => ReferenceKind::Schema,
    ];

    private const array PATH_ITEM_MEMBERS = [
        'get' => ReferenceKind::Operation,
        'put' => ReferenceKind::Operation,
        'post' => ReferenceKind::Operation,
        'delete' => ReferenceKind::Operation,
        'options' => ReferenceKind::Operation,
        'head' => ReferenceKind::Operation,
        'patch' => ReferenceKind::Operation,
        'trace' => ReferenceKind::Operation,
    ];

    private const array SCHEMA_MAPS = [
        '$defs' => ReferenceKind::Schema,
        'definitions' => ReferenceKind::Schema,
        'properties' => ReferenceKind::Schema,
        'patternProperties' => ReferenceKind::Schema,
        'dependentSchemas' => ReferenceKind::Schema,
    ];

    private const array SCHEMA_LISTS = [
        'allOf' => ReferenceKind::Schema,
        'anyOf' => ReferenceKind::Schema,
        'oneOf' => ReferenceKind::Schema,
        'prefixItems' => ReferenceKind::Schema,
    ];

    /**
     * Visit only fields whose specification-defined values contain API objects.
     *
     * @return Generator<int, array{SourceTarget, ReferenceKind}>
     */
    public function children(SourceTarget $target, ReferenceKind $kind, OpenApiVersion $version): Generator
    {
        if ($target->node->kind !== SourceKind::Object) {
            return;
        }

        if (in_array($kind, [
            ReferenceKind::Operation, ReferenceKind::Parameter, ReferenceKind::RequestBody, ReferenceKind::Response,
            ReferenceKind::Header, ReferenceKind::Callback, ReferenceKind::SecurityScheme,
            ReferenceKind::Link, ReferenceKind::Example,
        ], true) && $target->node->get('$ref') !== null) {
            return;
        }

        $members = match ($kind) {
            ReferenceKind::Schema => self::SCHEMA_MEMBERS,
            ReferenceKind::PathItem => self::PATH_ITEM_MEMBERS,
            ReferenceKind::Operation => ['requestBody' => ReferenceKind::RequestBody],
            ReferenceKind::Parameter, ReferenceKind::Header, ReferenceKind::MediaType, ReferenceKind::Response => ['schema' => ReferenceKind::Schema],
            default => [],
        };

        if ($kind === ReferenceKind::PathItem && $version === OpenApiVersion::OpenApi32) {
            $members['query'] = ReferenceKind::Operation;
        }

        foreach ($members as $name => $childKind) {
            if (($child = $target->get($name)) !== null) {
                yield [$child, $childKind];
            }
        }

        $maps = match ($kind) {
            ReferenceKind::Schema => self::SCHEMA_MAPS,
            ReferenceKind::OpenApi => ['paths' => ReferenceKind::PathItem, 'webhooks' => ReferenceKind::PathItem],
            ReferenceKind::Operation => ['responses' => ReferenceKind::Response, 'callbacks' => ReferenceKind::Callback],
            ReferenceKind::RequestBody, ReferenceKind::Parameter, ReferenceKind::Header => ['content' => ReferenceKind::MediaType],
            ReferenceKind::Response => ['content' => ReferenceKind::MediaType, 'headers' => ReferenceKind::Header],
            ReferenceKind::MediaType => ['encoding' => ReferenceKind::Encoding],
            ReferenceKind::Encoding => ['headers' => ReferenceKind::Header],
            default => [],
        };

        if ($kind === ReferenceKind::PathItem && $version === OpenApiVersion::OpenApi32) {
            $maps['additionalOperations'] = ReferenceKind::Operation;
        }

        foreach ($maps as $name => $childKind) {
            yield from $this->entries(
                $target->get($name),
                $childKind,
                SourceKind::Object,
                extensions: $name === 'paths' || $name === 'responses',
            );
        }

        $lists = match ($kind) {
            ReferenceKind::Schema => self::SCHEMA_LISTS,
            ReferenceKind::PathItem, ReferenceKind::Operation => ['parameters' => ReferenceKind::Parameter],
            default => [],
        };

        foreach ($lists as $name => $childKind) {
            yield from $this->entries($target->get($name), $childKind, SourceKind::Array);
        }

        if ($kind === ReferenceKind::OpenApi && ($components = $target->get('components')) !== null) {
            foreach ([
                'schemas' => ReferenceKind::Schema,
                'responses' => ReferenceKind::Response,
                'parameters' => ReferenceKind::Parameter,
                'requestBodies' => ReferenceKind::RequestBody,
                'headers' => ReferenceKind::Header,
                'callbacks' => ReferenceKind::Callback,
                'pathItems' => ReferenceKind::PathItem,
            ] as $name => $childKind) {
                yield from $this->entries($components->get($name), $childKind, SourceKind::Object);
            }
        }

        if ($kind === ReferenceKind::Callback) {
            yield from $this->entries($target, ReferenceKind::PathItem, SourceKind::Object, extensions: true);
        }
    }

    /**
     * Yield typed members without interpreting malformed, unused containers.
     *
     * @param SourceKind::Array|SourceKind::Object $container
     * @return Generator<int, array{SourceTarget, ReferenceKind}>
     */
    private function entries(?SourceTarget $target, ReferenceKind $kind, SourceKind $container, bool $extensions = false): Generator
    {
        if ($target === null || $target->node->kind !== $container) {
            return;
        }

        foreach ($container === SourceKind::Object ? $target->node->members() : $target->node->items() as $key => $node) {
            if ($extensions && (str_starts_with((string) $key, 'x-') || $key === '$ref')) {
                continue;
            }

            yield [new SourceTarget($node, $target->address->child($key)), $kind];
        }
    }
}
