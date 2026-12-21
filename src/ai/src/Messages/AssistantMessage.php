<?php

declare(strict_types=1);

namespace Hypervel\Ai\Messages;

use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Support\Collection;

class AssistantMessage extends Message
{
    /** @var Collection<int, ToolCall> */
    public Collection $toolCalls;

    /**
     * Raw provider replay state populated by the SDK's response parser.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $replayBlocks = [];

    /**
     * The provider the replay state belongs to, or null when it was produced within the current run.
     */
    public ?string $replayBlocksProvider = null;

    /**
     * Create a new text conversation message instance.
     *
     * @param null|Collection<int, ToolCall> $toolCalls
     * @param array<int, array<string, mixed>> $replayBlocks
     */
    public function __construct(string $content, ?Collection $toolCalls = null, array $replayBlocks = [], ?string $replayBlocksProvider = null)
    {
        parent::__construct('assistant', $content);

        $this->toolCalls = $toolCalls ?: new Collection;
        $this->replayBlocks = $replayBlocks;
        $this->replayBlocksProvider = $replayBlocksProvider;
    }
}
