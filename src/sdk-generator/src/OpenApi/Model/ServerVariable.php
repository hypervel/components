<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class ServerVariable
{
    /**
     * Retain a server variable's default, choices and source metadata.
     *
     * @param null|non-empty-list<string> $enum
     */
    public function __construct(
        public string $name,
        public string $default,
        public ?array $enum,
        public ?string $description,
        public SourceTarget $rawSource,
    ) {
    }
}
