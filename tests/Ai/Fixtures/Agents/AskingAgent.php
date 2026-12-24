<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Agents;

use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Promptable;
use Hypervel\Tests\Ai\Fixtures\Tools\ChoiceTool;
use Hypervel\Tests\Ai\Fixtures\Tools\ReceiptTool;
use Hypervel\Tests\Ai\Fixtures\Tools\SilentGeolocationTool;

class AskingAgent implements Agent, HasTools
{
    use Promptable;

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): string
    {
        return 'You put cards in front of the user.';
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        return [new ChoiceTool, new ReceiptTool, new SilentGeolocationTool];
    }
}
