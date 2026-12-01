<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class SecurityRequirements
{
    /**
     * Retain OR alternatives containing AND schemes and their required scopes.
     *
     * @param list<array<array-key, list<string>>> $alternatives
     */
    public function __construct(
        public array $alternatives,
        public AuthRequirement $requirement,
        public ?SourceTarget $rawSource,
    ) {
    }
}
