<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Tools;

use Hypervel\Ai\Contracts\RequiresInput;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Stringable;

class SilentGeolocationTool implements RequiresInput, Tool
{
    /**
     * Get the tool's description.
     */
    public function description(): string
    {
        return 'Reads the browser location, unless it already has one.';
    }

    /**
     * Get the schema for the values the caller must supply.
     */
    public function input(JsonSchema $schema, Request $request): array
    {
        return ['latitude' => $schema->string()->required()];
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        return 'at: ' . $request['latitude'];
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return ['latitude' => $schema->string()];
    }
}
