<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Mcp\Exceptions\InputRequiredException;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

class ListRootsInputRequiredTool extends Tool
{
    protected string $name = 'test_input_required_result_list_roots';

    protected string $description = 'Tests requesting the client roots through an input required result';

    /**
     * Request the client's roots list.
     */
    public function handle(Request $request): Response
    {
        $responses = $request->inputResponses();

        if (! isset($responses['roots'])) {
            throw new InputRequiredException([
                'roots' => [
                    'method' => 'roots/list',
                    'params' => [],
                ],
            ], $responses);
        }

        return Response::text('Roots received.');
    }
}
