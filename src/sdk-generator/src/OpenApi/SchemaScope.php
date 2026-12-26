<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use Psr\Http\Message\UriInterface;

use function in_array;
use function str_ends_with;
use function substr;

readonly class SchemaScope
{
    /**
     * Retain the base URI and optional dialect declaration for a schema region.
     */
    public function __construct(
        public UriInterface $base,
        public ?SourceNode $dialect = null,
    ) {
    }

    /**
     * Determine whether the declared vocabulary has known schema-bearing fields.
     *
     * @phpstan-assert-if-false !=null $this->dialect
     */
    public function isSupported(): bool
    {
        if ($this->dialect === null) {
            return true;
        }

        if ($this->dialect->kind !== SourceKind::String) {
            return false;
        }

        $dialect = $this->dialect->string();
        $dialect = str_ends_with($dialect, '#') ? substr($dialect, 0, -1) : $dialect;

        return in_array($dialect, [
            'http://json-schema.org/draft/2020-12/schema',
            'https://json-schema.org/draft/2020-12/schema',
            'https://spec.openapis.org/oas/3.1/dialect/base',
            'https://spec.openapis.org/oas/3.2/dialect/base',
        ], true);
    }
}
