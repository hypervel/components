<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts;

use Hypervel\Ai\Tools\Request;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\JsonSchema\Types\Type;

interface RequiresInput
{
    /**
     * Get the schema for the values the caller must supply; the tool pauses only while a required value is missing or invalid.
     *
     * @return array<string, Type>
     */
    public function input(JsonSchema $schema, Request $request): array;
}
