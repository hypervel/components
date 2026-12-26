<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\Parameter;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_fill_keys;
use function array_keys;
use function implode;
use function in_array;
use function preg_match;
use function preg_match_all;
use function serialize;
use function str_replace;
use function strpbrk;
use function strtolower;

class ParameterNormalizer
{
    /**
     * Share media parsing without retaining mutable operation state.
     */
    public function __construct(private readonly MediaNormalizer $media)
    {
    }

    /**
     * Merge parameters by name and location before consuming their value schemas.
     *
     * @return list<Parameter>
     */
    public function forOperation(OperationMetadata $operation, ReferenceResolver $references): array
    {
        $parameters = [];

        foreach ([$operation->pathItem->fields['parameters'] ?? null, $operation->rawSource->get('parameters')] as $list) {
            if ($list === null) {
                continue;
            }

            if ($list->node->kind !== SourceKind::Array) {
                throw new InvalidOpenApiException('Parameters must be an array.', $list->node->location);
            }

            $seen = [];

            foreach ($list->node->items() as $index => $node) {
                $rawSource = new SourceTarget($node, $list->address->child($index));
                [$source, $description] = $this->resolve($rawSource, $references);
                $nameNode = $this->stringNode($source, 'name', required: true);
                $locationNode = $this->stringNode($source, 'in', required: true);
                $name = $nameNode->string();
                $location = $locationNode->string();
                $key = serialize([$location, $name]);

                if (isset($seen[$key])) {
                    throw new InvalidOpenApiException("Duplicate parameter [{$name}] in [{$location}].", $rawSource->node->location);
                }

                $seen[$key] = true;
                $parameters[$key] = [$rawSource, $source, $description, $nameNode, $locationNode];
            }
        }

        $result = [];
        $headers = [];
        $body = null;
        $form = null;

        foreach ($parameters as [$rawSource, $source, $description, $nameNode, $locationNode]) {
            $name = $nameNode->string();
            $location = $locationNode->string();

            if ($location === 'header') {
                $header = strtolower($name);

                if (in_array($header, ['accept', 'content-type', 'authorization'], true)) {
                    continue;
                }

                if (isset($headers[$header])) {
                    throw new InvalidOpenApiException("Header parameter [{$name}] collides with [{$headers[$header]}] after case normalization.", $rawSource->node->location);
                }

                $headers[$header] = $name;
            }

            $parameter = $this->parameter($rawSource, $source, $description, $nameNode, $locationNode, $references->version($source));

            if ($location === 'body') {
                if ($body !== null) {
                    throw new InvalidOpenApiException('An operation may have only one body parameter.', $rawSource->node->location);
                }

                $body = $parameter;
            } elseif ($location === 'formData') {
                $form ??= $parameter;
            }

            $result[] = $parameter;
        }

        if ($body !== null && $form !== null) {
            throw new InvalidOpenApiException('Body and formData parameters cannot be combined in one operation.', $body->rawSource->node->location);
        }

        $this->ensurePathParameters($operation, $result);

        return $result;
    }

    /**
     * Require a matching declaration for every path template expression.
     *
     * @param list<Parameter> $parameters
     */
    private function ensurePathParameters(OperationMetadata $operation, array $parameters): void
    {
        preg_match_all('/\{([^{}]+)\}/', $operation->path, $matches);

        if (strpbrk(str_replace($matches[0], '', $operation->path), '{}') !== false) {
            throw new InvalidOpenApiException('The operation path contains an invalid template expression.', $operation->pathItem->rawSource->node->location);
        }

        $names = array_fill_keys($matches[1], true);

        foreach ($parameters as $parameter) {
            if ($parameter->location !== 'path') {
                continue;
            }

            if (! isset($names[$parameter->name])) {
                throw new InvalidOpenApiException("Path parameter [{$parameter->name}] is not present in [{$operation->path}].", $parameter->rawSource->node->location);
            }

            unset($names[$parameter->name]);
        }

        if ($names !== []) {
            throw new InvalidOpenApiException('Missing path parameters: ' . implode(', ', array_keys($names)) . '.', $operation->occurrence->node->location);
        }
    }

    /**
     * Resolve parameter references while retaining permitted description overrides.
     *
     * @return array{SourceTarget, ?SourceTarget}
     */
    private function resolve(SourceTarget $source, ReferenceResolver $references): array
    {
        $seen = [];
        $description = null;

        while (true) {
            if ($source->node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('A parameter must be an object.', $source->node->location);
            }

            if (isset($seen[$source->address->key()])) {
                throw new InvalidOpenApiException('Cyclic parameter reference.', $source->node->location);
            }

            $seen[$source->address->key()] = true;
            $reference = $source->get('$ref');

            if ($reference === null) {
                return [$source, $description];
            }

            if (in_array($references->version($source), [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true)) {
                $description ??= $source->get('description');
            }

            $source = $references->resolve($reference, ReferenceKind::Parameter);
        }
    }

    /**
     * Normalize the effective parameter's value and serialization vocabulary.
     */
    private function parameter(
        SourceTarget $rawSource,
        SourceTarget $source,
        ?SourceTarget $description,
        SourceNode $nameNode,
        SourceNode $locationNode,
        OpenApiVersion $version,
    ): Parameter {
        $name = $nameNode->string();
        $location = $locationNode->string();
        $swagger = $version === OpenApiVersion::Swagger20;
        $locations = $swagger ? ['path', 'query', 'header', 'body', 'formData'] : ['path', 'query', 'header', 'cookie'];

        if (! in_array($location, $locations, true)) {
            throw new InvalidOpenApiException("Unsupported parameter location [{$location}].", $locationNode->location);
        }

        if (in_array($location, ['header', 'cookie'], true) && ! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $name)) {
            throw new InvalidOpenApiException('Header and cookie parameter names must use token syntax.', $nameNode->location);
        }

        $required = $this->boolean($source, 'required');

        if ($location === 'path' && ! $required) {
            throw new InvalidOpenApiException('A path parameter must be required.', $source->node->location->child('required'));
        }

        $schema = null;
        $contentType = null;
        $style = null;
        $explode = false;
        $collectionFormat = null;

        if ($swagger && $location !== 'body') {
            $typeNode = $this->stringNode($source, 'type', required: true);
            $type = $typeNode->string();

            if ($type === 'file' && $location !== 'formData') {
                throw new InvalidOpenApiException('A file parameter must be in formData.', $typeNode->location);
            }

            if (! in_array($type, ['string', 'number', 'integer', 'boolean', 'array', 'file'], true)) {
                throw new InvalidOpenApiException('The type is not supported at this parameter location.', $typeNode->location);
            }

            $schema = $source;

            if ($type === 'array') {
                $collectionFormat = $this->stringNode($source, 'collectionFormat')?->string() ?? 'csv';
                $formats = in_array($location, ['query', 'formData'], true) ? ['csv', 'ssv', 'tsv', 'pipes', 'multi'] : ['csv', 'ssv', 'tsv', 'pipes'];

                if (! in_array($collectionFormat, $formats, true)) {
                    throw new InvalidOpenApiException('The collectionFormat is not supported at this parameter location.', $source->node->location->child('collectionFormat'));
                }
            }
        } else {
            $value = $source->get('schema');
            $content = $swagger ? null : $source->get('content');

            if (($value === null) === ($content === null)) {
                throw new InvalidOpenApiException('A parameter must declare exactly one schema or content value.', $source->node->location);
            }

            if ($content !== null) {
                $media = $this->media->single($content, $version);
                $contentType = $media->type;
                $value = $media->schema;
            }

            $schema = $value;

            if (! $swagger && $content === null) {
                $default = in_array($location, ['path', 'header'], true) ? 'simple' : 'form';
                $style = $this->stringNode($source, 'style')?->string() ?? $default;
                $styles = match ($location) {
                    'path' => ['simple', 'label', 'matrix'],
                    'query' => ['form', 'spaceDelimited', 'pipeDelimited', 'deepObject'],
                    'header' => ['simple'],
                    default => ['form'],
                };

                if (! in_array($style, $styles, true)) {
                    throw new InvalidOpenApiException('The style is not supported at this parameter location.', $source->node->location->child('style'));
                }

                $explode = $this->boolean($source, 'explode', $style === 'form');
            }
        }

        if ($description !== null && $description->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException('A parameter description must be a string.', $description->node->location);
        }

        $declaredDescription = $this->stringNode($source, 'description')?->string();

        return new Parameter(
            $name,
            $location,
            $required,
            $schema,
            $contentType,
            $style,
            $explode,
            $collectionFormat,
            ! $swagger && $location === 'query' && $this->boolean($source, 'allowReserved'),
            in_array($location, $swagger ? ['query', 'formData'] : ['query'], true) && $this->boolean($source, 'allowEmptyValue'),
            $description?->node->string() ?? $declaredDescription,
            ! $swagger && $this->boolean($source, 'deprecated'),
            $rawSource,
            $source,
        );
    }

    /**
     * Read a parameter's string field without coercing source values.
     *
     * @return ($required is true ? SourceNode : null|SourceNode)
     */
    private function stringNode(SourceTarget $source, string $field, bool $required = false): ?SourceNode
    {
        $value = $source->node->get($field);

        if ($value === null && ! $required) {
            return null;
        }

        if ($value?->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("Parameter field [{$field}] must be a string.", $value->location ?? $source->node->location->child($field));
        }

        return $value;
    }

    /**
     * Read parameter flags with the specification's owning default.
     */
    private function boolean(SourceTarget $source, string $field, bool $default = false): bool
    {
        $value = $source->node->get($field);

        if ($value !== null && $value->kind !== SourceKind::Boolean) {
            throw new InvalidOpenApiException("Parameter field [{$field}] must be a boolean.", $value->location);
        }

        return $value?->boolean() ?? $default;
    }
}
