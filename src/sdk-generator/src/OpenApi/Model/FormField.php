<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\MediaType;

readonly class FormField
{
    /**
     * Describe one form value without introducing non-JSON types into its schema graph.
     *
     * @param list<MediaType> $contentTypes
     * @param null|list<string> $types
     * @param array<array-key, Header> $headers
     */
    public function __construct(
        public ValueCodec $codec,
        public ?SchemaUse $schema,
        public array $contentTypes,
        public ?array $types,
        public ?string $style = null,
        public bool $explode = false,
        public bool $allowReserved = false,
        public ?string $collectionFormat = null,
        public array $headers = [],
    ) {
    }
}
