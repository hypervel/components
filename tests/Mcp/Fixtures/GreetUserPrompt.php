<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Fixtures;

use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\Prompts\Argument;

class GreetUserPrompt extends Prompt
{
    /**
     * Get the prompt arguments.
     */
    public function arguments(): array
    {
        return [
            new Argument('name', 'The name of the user to greet.', required: true),
            new Argument('tone', 'The tone of the greeting.'),
        ];
    }

    /**
     * Return a static greeting prompt response.
     */
    public function handle(): Response
    {
        return Response::text('Say hello to the user.');
    }
}
