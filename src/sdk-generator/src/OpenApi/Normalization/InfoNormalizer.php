<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Normalization;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\ApiInfo;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

class InfoNormalizer
{
    /**
     * Read the API metadata consumed by generated documentation and manifests.
     */
    public function normalize(SourceTarget $entry): ApiInfo
    {
        $info = $entry->get('info');

        if ($info?->node->kind !== SourceKind::Object) {
            throw new InvalidOpenApiException('API info must be an object.', $info?->node->location ?? $entry->node->location->child('info'));
        }

        return new ApiInfo(
            $this->string($info, 'title', required: true),
            $this->string($info, 'version', required: true),
            $this->string($info, 'description'),
            $info,
        );
    }

    /**
     * Read an API info string field with its source-located failure.
     *
     * @return ($required is true ? string : null|string)
     */
    private function string(SourceTarget $info, string $field, bool $required = false): ?string
    {
        $value = $info->get($field);

        if ($value === null && ! $required) {
            return null;
        }

        if ($value?->node->kind !== SourceKind::String) {
            throw new InvalidOpenApiException("API info [{$field}] must be a string.", $value?->node->location ?? $info->node->location->child($field));
        }

        return $value->node->string();
    }
}
