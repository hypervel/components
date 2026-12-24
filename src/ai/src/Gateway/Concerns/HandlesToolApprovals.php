<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use Hypervel\Ai\Approvals\Approval;
use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\Data\ToolResult;
use Hypervel\Support\Collection;

use function array_pop;
use function assert;
use function count;
use function end;
use function in_array;

trait HandlesToolApprovals
{
    /**
     * Get the unresolved tool calls in the latest assistant turn, plus the ids already answered.
     *
     * @param Message[] $messages
     * @return array{Collection<int, ToolCall>, array<int, string>}
     */
    protected function pendingToolCalls(array $messages): array
    {
        $resolved = collect($messages)
            ->whereInstanceOf(ToolResultMessage::class)
            ->flatMap(fn (ToolResultMessage $message): Collection => $message->toolResults)
            ->pluck('id')
            ->all();

        for ($index = count($messages) - 1; $index >= 0; --$index) {
            $message = $messages[$index];

            if (! $message instanceof AssistantMessage) {
                continue;
            }

            return [
                $message->toolCalls
                    ->reject(fn (ToolCall $toolCall): bool => in_array($toolCall->id, $resolved, true))
                    ->values(),
                $resolved,
            ];
        }

        return [collect(), $resolved];
    }

    /**
     * Append a resume's tool results, merging into the pause turn's partial results so one assistant turn keeps one answering message.
     *
     * @param Message[] $messages
     * @param array<int, ToolResult> $toolResults
     * @return array{Message[], Message[]}
     */
    protected function appendApprovalResults(array $messages, array $toolResults): array
    {
        $last = end($messages);

        if ($last instanceof ToolResultMessage) {
            array_pop($messages);

            $toolResults = [...$last->toolResults->all(), ...$toolResults];
        }

        $answer = new ToolResultMessage($this->inCallOrder(collect($toolResults), $messages));

        $messages[] = $answer;

        return [$messages, [$answer]];
    }

    /**
     * Order a turn's tool results by its calls, as a stored conversation replays them.
     *
     * @param Collection<int, ToolResult> $toolResults
     * @param Message[] $messages
     * @return Collection<int, ToolResult>
     */
    protected function inCallOrder(Collection $toolResults, array $messages): Collection
    {
        $assistant = $messages[$this->latestAssistantTurnIndex($messages)];
        assert($assistant instanceof AssistantMessage);

        $positions = $assistant->toolCalls->pluck('id')->flip();

        return $toolResults->sortBy(fn (ToolResult $result): int => $positions[$result->id] ?? PHP_INT_MAX)->values();
    }

    /**
     * Settle unresolved historical tool calls so the history remains replayable, optionally leaving the latest assistant turn for a resume to decide.
     *
     * @param Message[] $messages
     * @return Message[]
     */
    protected function settleAbandonedToolCalls(array $messages, bool $exceptLatestAssistantTurn = false): array
    {
        $resolved = collect($messages)
            ->whereInstanceOf(ToolResultMessage::class)
            ->flatMap(fn (ToolResultMessage $message): Collection => $message->toolResults)
            ->pluck('id')
            ->flip()
            ->all();

        $bound = $exceptLatestAssistantTurn ? $this->latestAssistantTurnIndex($messages) : count($messages);

        $output = [];

        for ($index = 0, $count = count($messages); $index < $count; ++$index) {
            $message = $messages[$index];

            if ($index >= $bound || ! $message instanceof AssistantMessage) {
                $output[] = $message;

                continue;
            }

            $dangling = $message->toolCalls->reject(
                fn (ToolCall $toolCall): bool => isset($resolved[$toolCall->id])
            )->values();

            $output[] = $message;

            if ($dangling->isEmpty()) {
                continue;
            }

            $placeholders = $dangling->map(fn (ToolCall $toolCall): ToolResult => new ToolResult(
                $toolCall->id,
                $toolCall->name,
                $toolCall->arguments,
                'This tool call was not executed before the conversation continued.',
                $toolCall->resultId,
                denied: true,
            ));

            $next = $messages[$index + 1] ?? null;

            if ($next instanceof ToolResultMessage) {
                $output[] = new ToolResultMessage($next->toolResults->concat($placeholders)->values());

                ++$index;
            } else {
                $output[] = new ToolResultMessage($placeholders->values());
            }
        }

        return $output;
    }

    /**
     * Find the index of the latest assistant message, or the message count when there is none.
     *
     * @param Message[] $messages
     */
    protected function latestAssistantTurnIndex(array $messages): int
    {
        for ($index = count($messages) - 1; $index >= 0; --$index) {
            if ($messages[$index] instanceof AssistantMessage) {
                return $index;
            }
        }

        return count($messages);
    }

    /**
     * Build pending approval requests for the given tool calls.
     *
     * @param Collection<int, ToolCall> $toolCalls
     * @param Collection<string, ?Approval> $approvals
     * @return Collection<int, PendingApproval>
     */
    protected function pendingApprovalsFor(Collection $toolCalls, Collection $approvals): Collection
    {
        return $toolCalls->map(fn (ToolCall $toolCall): PendingApproval => $this->pendingApproval(
            $toolCall,
            $approvals[$toolCall->id],
        ))->values();
    }

    /**
     * Build the pending approval handed to the caller.
     */
    protected function pendingApproval(ToolCall $toolCall, Approval $approval): PendingApproval
    {
        return new PendingApproval(
            $toolCall->id,
            $toolCall->name,
            $toolCall->arguments,
            $approval->reason,
            $approval->inputSchema,
            $approval->data,
        );
    }
}
