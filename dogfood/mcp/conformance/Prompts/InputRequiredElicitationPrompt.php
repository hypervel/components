<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Prompts;

use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Prompt;

class InputRequiredElicitationPrompt extends Prompt
{
    protected string $name = 'test_input_required_result_prompt';

    protected string $description = 'Tests elicitation through a prompt input required result';

    /**
     * Request user context and return the prompt text.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('What context should the prompt use?', fn (JsonSchema $schema): array => [
            'context' => $schema->string()->required(),
        ], 'user_context');

        return Response::text("Use this context: {$response['context']}");
    }
}
