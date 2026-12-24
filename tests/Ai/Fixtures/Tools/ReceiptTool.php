<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Tools;

use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Ai\Tools\Response;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Stringable;

class ReceiptTool implements Tool
{
    /**
     * Get the tool's description.
     */
    public function description(): string
    {
        return 'Shows a receipt.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): Stringable|string
    {
        return new Response("Total: {$request['total']}", data: ['total' => $request['total']]);
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
