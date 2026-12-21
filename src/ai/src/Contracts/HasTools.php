<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts;

use Hypervel\Ai\Providers\Tools\ProviderTool;

/**
 * @phpstan-type AgentToolInput Agent|ProviderTool|Tool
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
