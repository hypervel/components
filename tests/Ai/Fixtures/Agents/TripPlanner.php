<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Agents;

use Hypervel\Ai\Concerns\RemembersConversations;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Contracts\RemembersConversations as RemembersConversationsContract;
use Hypervel\Ai\Promptable;
use Hypervel\Tests\Ai\Fixtures\Tools\AskUser;

class TripPlanner implements Agent, HasTools, RemembersConversationsContract
{
    use Promptable;
    use RemembersConversations;

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): string
    {
        return 'You plan trips. When a preference is unclear, call AskUser instead of guessing.';
    }

    /**
     * Get the tools available to the agent.
     */
    public function tools(): iterable
    {
        return [new AskUser];
    }
}
