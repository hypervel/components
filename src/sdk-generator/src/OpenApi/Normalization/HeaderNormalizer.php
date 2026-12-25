<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\Header;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function in_array;
use function ksort;
use function preg_match;
use function strtolower;

class HeaderNormalizer
{
    /**
     * Share the parameter and header content contract.
     */
    public function __construct(private readonly MediaNormalizer $media)
    {
    }

    /**
     * Normalize header declarations using case-insensitive wire identities.
     *
     * @return array<array-key, Header>
     */
    public function normalize(?SourceTarget $headers, ReferenceResolver $references): array
    {
        if ($headers === null) {
            return [];
        }

        if ($headers->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Headers must be an object.', $headers->node->location);
        }

        $result = [];

        foreach ($headers->node->members() as $name => $node) {
            $name = (string) $name;
            $key = strtolower($name);

            if ($key === 'content-type') {
                continue;
            }

            if (! preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $name)) {
                throw new InvalidOpenApiException('A header name must use token syntax.', $node->location);
            }

            if (isset($result[$key])) {
                throw new InvalidOpenApiException("Header [{$name}] collides with [{$result[$key]->name}] after case normalization.", $node->location);
            }

            $source = new SourceTarget($node, $headers->address->child($name));
            $result[$key] = $this->header($name, $source, $references);
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * Resolve a header and retain its source-dependent value grammar.
     */
    private function header(string $name, SourceTarget $rawSource, ReferenceResolver $references): Header
    {
        $source = $rawSource;
        $seen = [];
        $description = null;

        while (true) {
            if ($source->node->kind !== SourceKind::Object) {
                throw new InvalidOpenApiException('A header must be an object.', $source->node->location);
            }

            if (isset($seen[$source->address->key()])) {
                throw new InvalidOpenApiException('Cyclic header reference.', $source->node->location);
            }

            $seen[$source->address->key()] = true;
            $version = $references->version($source);
            $reference = $source->get('$ref');

            if ($reference === null) {
                break;
            }

            if ($version === OpenApiVersion::Swagger20) {
                throw new InvalidOpenApiException('Swagger Header Objects do not support references.', $reference->node->location);
            }

            if (in_array($version, [OpenApiVersion::OpenApi31, OpenApiVersion::OpenApi32], true)) {
                $description ??= $source->get('description');
            }

            $source = $references->resolve($reference, ReferenceKind::Header);
        }

        $swagger = $version === OpenApiVersion::Swagger20;
        $contentType = null;
        $style = null;
        $explode = false;
        $collectionFormat = null;

        if ($swagger) {
            $type = $this->string($source, 'type');

            if (! in_array($type, ['string', 'number', 'integer', 'boolean', 'array'], true)) {
                throw new InvalidOpenApiException('A Swagger header must declare a supported primitive or array type.', $source->node->location->child('type'));
            }

            $schema = $source;

            if ($type === 'array') {
                $collectionFormat = $this->string($source, 'collectionFormat') ?? 'csv';

                if (! in_array($collectionFormat, ['csv', 'ssv', 'tsv', 'pipes'], true)) {
                    throw new InvalidOpenApiException('The collectionFormat is not supported for a header.', $source->get('collectionFormat')->node->location);
                }
            }
        } else {
            foreach (['name', 'in', 'allowReserved', 'allowEmptyValue'] as $field) {
                if (($value = $source->get($field)) !== null) {
                    throw new InvalidOpenApiException("A Header Object cannot declare [{$field}].", $value->node->location);
                }
            }

            $schema = $source->get('schema');
            $content = $source->get('content');

            if (($schema === null) === ($content === null)) {
                throw new InvalidOpenApiException('A header must declare exactly one schema or content value.', $source->node->location);
            }

            if ($content === null) {
                $style = $this->string($source, 'style') ?? 'simple';

                if ($style !== 'simple') {
                    throw new InvalidOpenApiException('A header style must be simple.', $source->get('style')->node->location);
                }

                $explode = $this->boolean($source, 'explode');
            } else {
                $media = $this->media->single($content, $version);
                $contentType = $media->type;
                $schema = $media->schema;
            }
        }

        if ($description !== null && $description->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException('A header description must be a string.', $description->node->location);
        }

        $declaredDescription = $this->string($source, 'description');

        return new Header(
            $name,
            $schema,
            $contentType,
            $style,
            $explode,
            $collectionFormat,
            ! $swagger && $this->boolean($source, 'required'),
            ! $swagger && $this->boolean($source, 'deprecated'),
            $description?->node->string() ?? $declaredDescription,
            $rawSource,
            $source,
        );
    }

    /**
     * Read optional header text without coercing provider values.
     */
    private function string(SourceTarget $source, string $field): ?string
    {
        $value = $source->node->get($field);

        if ($value !== null && $value->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("Header field [{$field}] must be a string.", $value->location);
        }

        return $value?->string();
    }

    /**
     * Read a header flag with its specification-defined false default.
     */
    private function boolean(SourceTarget $source, string $field): bool
    {
        $value = $source->node->get($field);

        if ($value !== null && $value->kind !== SourceKind::Boolean) {
            throw new InvalidOpenApiException("Header field [{$field}] must be a boolean.", $value->location);
        }

        return $value?->boolean() ?? false;
    }
}
