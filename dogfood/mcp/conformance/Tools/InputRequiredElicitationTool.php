<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

class InputRequiredElicitationTool extends Tool
{
    protected string $name = 'test_input_required_result_elicitation';

    protected string $description = 'Tests elicitation through an input required result';

    /**
     * Elicit the user's name and return a greeting.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('What is your name?', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ], 'user_name');

        return Response::text("Hello, {$response['name']}!");
    }
}
