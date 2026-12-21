<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\Conversational;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Messages\Message;

use function iterator_to_array;

/**
 * @phpstan-consistent-constructor
 * @phpstan-import-type AgentToolInput from HasTools
 */
class AnonymousAgent implements Agent, Conversational, HasTools
{
    use Promptable;

    /**
     * Create an ad-hoc agent with instructions, messages and tools.
     *
     * @param iterable<array-key, Message> $messages
     * @param iterable<array-key, AgentToolInput> $tools
     */
    public function __construct(public string $instructions, public iterable $messages, public iterable $tools)
    {
        $this->messages = iterator_to_array($messages, false);
        $this->tools = iterator_to_array($tools, false);
    }

    /**
     * Get the agent instructions.
     */
    public function instructions(): string
    {
        return $this->instructions;
    }

    /**
     * Get the conversation messages.
     */
    public function messages(): iterable
    {
        return $this->messages;
    }

    /**
     * Get the available tools.
     */
    public function tools(): iterable
    {
        return $this->tools;
    }
}
