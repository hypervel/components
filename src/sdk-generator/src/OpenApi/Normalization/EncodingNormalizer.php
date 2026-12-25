<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\Encoding;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use InvalidArgumentException;

use function array_fill_keys;
use function in_array;
use function ksort;

class EncodingNormalizer
{
    /**
     * Share the source's header references and version rules.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly HeaderNormalizer $headers,
    ) {
    }

    /**
     * Normalize applicable encodings after identifying declared and pruned fields.
     *
     * @param list<string> $properties
     * @param list<string> $excluded
     * @return array<array-key, Encoding>
     */
    public function normalize(MediaContent $content, MediaType $media, array $properties, array $excluded = []): array
    {
        $source = $content->encoding;
        $multipart = $media->type === 'multipart';
        $form = $media->type === 'application' && $media->subtype === 'x-www-form-urlencoded';

        if ($source === null || (! $multipart && ! $form)) {
            return [];
        }

        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('Encoding must be a map of property names.', $source->node->location);
        }

        $declared = array_fill_keys($properties, true);
        $pruned = array_fill_keys($excluded, true);
        $result = [];

        foreach ($source->node->members() as $name => $node) {
            if (! isset($declared[$name])) {
                throw new InvalidOpenApiException("Encoding key [{$name}] must name a declared schema property.", $node->location);
            }

            if (isset($pruned[$name])) {
                continue;
            }

            $target = new SourceTarget($node, $source->address->child($name));
            $version = $this->references->version($target);
            $styles = $form || ($multipart && $media->subtype === 'form-data' && $version !== OpenApiVersion::OpenApi30);
            $result[$name] = $this->encoding($target, $version, $multipart, $styles);
        }

        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * Distinguish explicit style serialization from content-type serialization.
     */
    private function encoding(SourceTarget $source, OpenApiVersion $version, bool $multipart, bool $styles): Encoding
    {
        if ($source->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('A property encoding must be an object.', $source->node->location);
        }

        if (($reference = $source->get('$ref')) !== null) {
            throw new InvalidOpenApiException('Encoding Objects do not support references.', $reference->node->location);
        }

        if ($version === OpenApiVersion::OpenApi32) {
            foreach (['encoding', 'prefixEncoding', 'itemEncoding'] as $field) {
                if (($value = $source->get($field)) !== null) {
                    throw new InvalidOpenApiException("OpenAPI 3.2 nested encoding field [{$field}] is not supported.", $value->node->location);
                }
            }
        }

        $style = null;
        $explode = false;
        $allowReserved = false;
        $contentTypes = [];

        if ($styles && ($source->get('style') !== null || $source->get('explode') !== null || $source->get('allowReserved') !== null)) {
            $style = $this->string($source, 'style') ?? 'form';

            if (! in_array($style, ['form', 'spaceDelimited', 'pipeDelimited', 'deepObject'], true)) {
                throw new InvalidOpenApiException("Encoding style [{$style}] must use a query parameter style.", $source->node->location->child('style'));
            }

            $explode = $this->boolean($source, 'explode') ?? ($style === 'form');
            $allowReserved = $this->boolean($source, 'allowReserved') ?? false;

            if ($style === 'deepObject' && ! $explode) {
                throw new InvalidOpenApiException('deepObject encoding requires explode: true.', $source->node->location);
            }

            if (in_array($style, ['spaceDelimited', 'pipeDelimited'], true) && $explode) {
                throw new InvalidOpenApiException("{$style} encoding requires explode: false.", $source->node->location);
            }
        } elseif (($type = $this->string($source, 'contentType')) !== null) {
            try {
                $contentTypes = MediaType::parseList($type);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidOpenApiException($exception->getMessage(), $source->node->location->child('contentType'), previous: $exception);
            }
        }

        return new Encoding(
            $contentTypes,
            $style,
            $explode,
            $allowReserved,
            $multipart ? $this->headers->normalize($source->get('headers'), $this->references) : [],
            $source,
        );
    }

    /**
     * Read an encoding's text without coercing invalid values.
     */
    private function string(SourceTarget $source, string $field): ?string
    {
        $value = $source->get($field);

        if ($value !== null && $value->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("Encoding [{$field}] must be a string.", $value->node->location);
        }

        return $value?->node->string();
    }

    /**
     * Preserve the distinction between an absent flag and an explicit false value.
     */
    private function boolean(SourceTarget $source, string $field): ?bool
    {
        $value = $source->get($field);

        if ($value !== null && $value->node->kind !== SourceKind::Boolean) {
            throw new InvalidOpenApiException("Encoding [{$field}] must be a boolean.", $value->node->location);
        }

        return $value?->node->boolean();
    }
}
