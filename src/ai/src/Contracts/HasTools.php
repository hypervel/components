<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts;

use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Mcp\Client\Primitives\Tool as ClientTool;
use Hypervel\Mcp\Server\Tool as ServerTool;

/**
 * @phpstan-type AgentToolInput Agent|ClientTool|ProviderTool|ServerTool|Tool
 */
interface HasTools
{
    /**
     * Get the tools available to the agent.
     *
     * @return iterable<array-key, AgentToolInput>
     */
    public function tools(): iterable;
}
