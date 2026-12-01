<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class ArrayShape
{
    /**
     * Retain positional and trailing value constraints without expanding their schemas.
     *
     * @param list<list<SourceTarget>> $prefixItems
     * @param false|list<SourceTarget> $items
     */
    public function __construct(public array $prefixItems, public false|array $items)
    {
    }
}
