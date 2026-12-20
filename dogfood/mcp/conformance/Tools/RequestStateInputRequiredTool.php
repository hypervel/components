<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

class RequestStateInputRequiredTool extends Tool
{
    protected string $name = 'test_input_required_result_request_state';

    protected string $description = 'Tests round tripping the request state';

    /**
     * Request confirmation to verify request state round-tripping.
     */
    public function handle(Request $request): Response
    {
        $request->ask('Please confirm', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        return Response::text('state-ok');
    }
}
