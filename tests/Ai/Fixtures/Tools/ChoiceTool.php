<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Tools;

use Hypervel\Ai\Contracts\RequiresInput;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Ai\Tools\Response;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Stringable;

class ChoiceTool implements RequiresInput, Tool
{
    public static int $inputRequests = 0;

    /**
     * Get the tool's description.
     */
    public function description(): string
    {
        return 'Asks the user to choose.';
    }

    /**
     * Get the schema for the values the caller must supply.
     */
    public function input(JsonSchema $schema, Request $request): array
    {
        ++static::$inputRequests;

        return ['answer' => $schema->string()->enum($request['options'] ?? [])->required()];
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        return new Response("chose: {$request['answer']}", data: ['chosen' => $request['answer']]);
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required(),
            'options' => $schema->array()->items($schema->string())->required(),
        ];
    }
}
