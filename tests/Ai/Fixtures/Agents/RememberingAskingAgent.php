<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Agents;

use Hypervel\Ai\Concerns\RemembersConversations;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Hypervel\Ai\Promptable;
use Hypervel\Tests\Ai\Fixtures\Tools\ChoiceTool;
use Hypervel\Tests\Ai\Fixtures\Tools\DescribedApprovalTool;
use Hypervel\Tests\Ai\Fixtures\Tools\GuardedGeolocationTool;
use Hypervel\Tests\Ai\Fixtures\Tools\ReceiptTool;
use Hypervel\Tests\Ai\Fixtures\Tools\SilentGeolocationTool;

class RememberingAskingAgent implements Agent, HasTools, RemembersConversationsContract
{
    use Promptable;
    use RemembersConversations;

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): string
    {
        return 'You put a choice in front of the user.';
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        return [new DescribedApprovalTool, new GuardedGeolocationTool, new ChoiceTool, new ReceiptTool, new SilentGeolocationTool];
    }
}
