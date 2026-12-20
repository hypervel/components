<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Mcp\Exceptions\InputRequiredException;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

class SamplingInputRequiredTool extends Tool
{
    protected string $name = 'test_input_required_result_sampling';

    protected string $description = 'Tests requesting a sampling turn through an input required result';

    /**
     * Request a client sampling completion.
     */
    public function handle(Request $request): Response
    {
        $responses = $request->inputResponses();

        if (! isset($responses['completion'])) {
            throw new InputRequiredException([
                'completion' => [
                    'method' => 'sampling/createMessage',
                    'params' => [
                        'messages' => [
                            [
                                'role' => 'user',
                                'content' => ['type' => 'text', 'text' => 'Say hello.'],
                            ],
                        ],
                        'maxTokens' => 100,
                    ],
                ],
            ], $responses);
        }

        return Response::text('Sampling complete.');
    }
}
