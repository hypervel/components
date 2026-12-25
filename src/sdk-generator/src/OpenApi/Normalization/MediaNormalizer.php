<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use InvalidArgumentException;

use function array_values;
use function count;

class MediaNormalizer
{
    /**
     * Read content candidates before choosing which representation to consume.
     *
     * @return list<MediaContent>
     */
    public function content(SourceTarget $source): array
    {
        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Content must be a map of media types.', $source->node->location);
        }

        $content = [];

        foreach ($source->node->members() as $name => $node) {
            $target = new SourceTarget($node, $source->address->child($name));
            $type = $this->type((string) $name, $target);
            $key = $type->key();

            if (isset($content[$key])) {
                throw new InvalidOpenApiException("Media type [{$name}] duplicates [{$content[$key]->rawSource->node->location}] after normalization; correct the source with a patch.", $node->location);
            }

            $content[$key] = new MediaContent(
                $type,
                $target->get('schema'),
                $target->get('encoding'),
                $target,
            );
        }

        return array_values($content);
    }

    /**
     * Read the sole content representation allowed on a parameter or header.
     */
    public function single(SourceTarget $source, OpenApiVersion $version): MediaContent
    {
        if ($source->node->kind !== SourceKind::Object || count($source->node->members()) !== 1) {
            throw new InvalidOpenApiException('Parameter or header content must contain exactly one media type.', $source->node->location);
        }

        $content = $this->content($source)[0];
        $this->validate($content, $version);

        return $content;
    }

    /**
     * Adapt an effective Swagger media list without inventing a body or a codec.
     *
     * @param 'consumes'|'produces' $field
     * @return non-empty-list<MediaContent>
     */
    public function swagger(
        OperationMetadata $operation,
        ReferenceResolver $references,
        string $field,
        SourceTarget $owner,
        ?SourceTarget $schema,
    ): array {
        $source = $operation->rawSource->get($field) ?? $references->entry()->get($field);

        if ($source !== null && $source->node->kind !== SourceKind::Array) {
            throw new InvalidOpenApiException("[{$field}] must be an array of media types.", $source->node->location);
        }

        if ($source === null || ($types = $source->node->items()) === []) {
            return [new MediaContent(MediaType::parse('*/*'), $schema, null, $source ?? $owner, unspecified: true)];
        }

        $content = [];

        foreach ($types as $index => $node) {
            $target = new SourceTarget($node, $source->address->child($index));

            if ($node->kind !== SourceKind::String) {
                throw new InvalidOpenApiException("[{$field}] entries must be media type strings.", $node->location);
            }

            $type = $this->type($node->string(), $target);
            $content[$type->key()] ??= new MediaContent($type, $schema, null, $target);
        }

        return array_values($content);
    }

    /**
     * Validate selected content without following unused schemas or encodings.
     */
    public function validate(MediaContent $content, OpenApiVersion $version): void
    {
        if ($version === OpenApiVersion::Swagger20) {
            return;
        }

        $source = $content->rawSource;

        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Selected media content must be an object.', $source->node->location);
        }

        if (($reference = $source->get('$ref')) !== null) {
            throw new InvalidOpenApiException('References to reusable Media Type Objects are not supported.', $reference->node->location);
        }

        if ($version === OpenApiVersion::OpenApi32) {
            foreach (['itemSchema', 'prefixEncoding', 'itemEncoding'] as $field) {
                if (($value = $source->get($field)) !== null) {
                    throw new InvalidOpenApiException("OpenAPI 3.2 media field [{$field}] is not supported.", $value->node->location);
                }
            }
        }
    }

    /**
     * Locate media syntax failures at their original declaration.
     */
    private function type(string $value, SourceTarget $source): MediaType
    {
        try {
            return MediaType::parse($value);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidOpenApiException($exception->getMessage(), $source->node->location, previous: $exception);
        }
    }
}
