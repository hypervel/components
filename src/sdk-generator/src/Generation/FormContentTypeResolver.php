<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_diff;
use function array_unique;
use function array_values;
use function count;
use function in_array;

class FormContentTypeResolver
{
    /**
     * Resolve source-defined defaults without applying PHP type policies.
     */
    public function __construct(
        private readonly ReferenceResolver $references,
        private readonly SchemaResolver $schemas,
    ) {
    }

    /**
     * Choose the default media type, or return null when the field admits no value.
     */
    public function resolve(?SchemaUse $use): ?MediaType
    {
        $seen = [];

        while ($use !== null) {
            if (isset($seen[$use->key()])) {
                throw new InvalidOpenApiException('A recursive array has no determinable default field contentType; declare its encoding explicitly.', $use->source->node->location);
            }

            $seen[$use->key()] = true;

            if ($use->inline && $use->source->get('type')?->node->value === 'file') {
                return MediaType::parse('application/octet-stream');
            }

            [$branches, $types] = $this->schemas->probe(
                [$use->source, ...$use->constraints],
                $use->inline,
                function (SourceTarget $target): bool {
                    if (! $this->references->scope($target)->isSupported()) {
                        throw new InvalidOpenApiException('An opaque dialect has no known default field media type; declare its encoding contentType explicitly.', $target->node->location);
                    }

                    return false;
                },
                outer: true,
            );

            if ($types === null) {
                return MediaType::parse('application/octet-stream');
            }

            if ($types === []) {
                if (count($seen) === 1) {
                    return null;
                }

                throw new InvalidOpenApiException('This form field accepts no value; correct the source with a patch.', $use->source->node->location);
            }

            $types = array_values(array_diff($types, ['null']));

            if ($types === ['array']) {
                $use = SchemaUse::fromConstraints($this->items($branches), $use->direction, $use->inline);
                continue;
            }

            $defaults = [];

            foreach ($types as $type) {
                $defaults[] = match ($type) {
                    'object' => 'application/json',
                    'array' => null,
                    'string' => $this->isBinary($branches) ? 'application/octet-stream' : 'text/plain',
                    default => 'text/plain',
                };
            }

            $defaults = array_values(array_unique($defaults));

            if (count($defaults) > 1 || in_array(null, $defaults, true)) {
                throw new InvalidOpenApiException('This field has conflicting default media types; declare its encoding contentType explicitly.', $use->source->node->location);
            }

            return MediaType::parse($defaults[0] ?? 'text/plain');
        }

        return MediaType::parse('application/octet-stream');
    }

    /**
     * Inspect string encoding without validating unrelated adapter-owned metadata.
     *
     * @param array<string, Schema> $branches
     */
    private function isBinary(array $branches): bool
    {
        $binary = false;

        foreach ($branches as $branch) {
            if ($this->isLegacy($branch)) {
                if ($branch->reference !== null) {
                    continue;
                }

                $format = $branch->rawSource->get('format');

                if ($format !== null && $format->node->kind !== SourceKind::String) {
                    throw new InvalidOpenApiException('Schema field [format] must be a string.', $format->node->location);
                }

                $binary = in_array($format?->node->value, ['binary', 'byte'], true) || $binary;
            } else {
                $binary = $branch->rawSource->get('contentEncoding') !== null || $binary;
            }
        }

        return $binary;
    }

    /**
     * Collect the items subschemas used by the default media table, not tuple positions.
     *
     * @param array<string, Schema> $branches
     * @return list<SourceTarget>
     */
    private function items(array $branches): array
    {
        $items = [];

        foreach ($branches as $branch) {
            $legacy = $this->isLegacy($branch);

            if ($legacy && $branch->reference !== null) {
                continue;
            }

            $item = $branch->rawSource->get('items');

            if ($item === null) {
                if ($legacy && in_array('array', $branch->types ?? [], true)) {
                    throw new InvalidOpenApiException('An array schema must declare items in this OpenAPI version.', $branch->rawSource->node->location->child('items'));
                }

                continue;
            }

            if ($item->node->kind !== SourceKind::Object && ($legacy || $item->node->kind !== SourceKind::Boolean)) {
                throw new InvalidOpenApiException('Array items must be a schema object, or a boolean in OpenAPI 3.1 and later.', $item->node->location);
            }

            if (Schema::booleanValue($item) === false) {
                return [];
            }

            $items[$item->address->key()] = $item;
        }

        return array_values($items);
    }

    /**
     * Identify versions whose reference siblings and binary formats follow legacy rules.
     */
    private function isLegacy(Schema $schema): bool
    {
        return in_array($this->references->version($schema->rawSource), [OpenApiVersion::Swagger20, OpenApiVersion::OpenApi30], true);
    }
}
