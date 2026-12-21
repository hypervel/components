<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

class TamperedStateInputRequiredTool extends Tool
{
    protected string $name = 'test_input_required_result_tampered_state';

    protected string $description = 'Tests rejection of a tampered request state';

    /**
     * Request confirmation to exercise tampered request state rejection.
     */
    public function handle(Request $request): Response
    {
        $request->ask('Do you confirm?', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        return Response::text('Confirmed.');
    }
}
