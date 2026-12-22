<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenAiCompatible\Concerns;

use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\MessageRole;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Support\Arr;

use function array_map;
use function array_values;
use function json_encode;

trait MapsChatCompletionMessages
{
    /**
     * Map the given Hypervel messages to Chat Completions messages format.
     *
     * @param array<int, Message> $messages
     * @return list<array<string, mixed>>
     */
    protected function mapMessagesToChat(array $messages, ?string $instructions = null): array
    {
        $chatMessages = [];

        if (filled($instructions)) {
            $chatMessages[] = [
                'role' => 'system',
                'content' => $instructions,
            ];
        }

        foreach ($messages as $message) {
            $message = Message::tryFrom($message);

            match ($message->role) {
                MessageRole::User => $this->mapUserMessage($message, $chatMessages),
                MessageRole::Assistant => $this->mapAssistantMessage($message, $chatMessages),
                MessageRole::ToolResult => $this->mapToolResultMessage($message, $chatMessages),
            };
        }

        return $chatMessages;
    }

    /**
     * Map a user message to Chat Completions format.
     *
     * @param array<int, array<string, mixed>> $chatMessages
     */
    protected function mapUserMessage(UserMessage|Message $message, array &$chatMessages): void
    {
        if (! $message instanceof UserMessage || $message->attachments->isEmpty()) {
            $chatMessages[] = [
                'role' => 'user',
                'content' => $message->content,
            ];

            return;
        }

        $chatMessages[] = [
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => $message->content],
                ...$this->mapAttachments($message->attachments),
            ],
        ];
    }

    /**
     * Map an assistant message to Chat Completions format.
     *
     * @param array<int, array<string, mixed>> $chatMessages
     * @param-out non-empty-array<int, array<string, mixed>> $chatMessages
     */
    protected function mapAssistantMessage(AssistantMessage|Message $message, array &$chatMessages): void
    {
        $msg = ['role' => 'assistant'];

        if (filled($message->content)) {
            $msg['content'] = $message->content;
        }

        if ($message instanceof AssistantMessage && $message->toolCalls->isNotEmpty()) {
            $msg['tool_calls'] = array_map(
                $this->serializeToolCallToChat(...),
                array_values($message->toolCalls->all()),
            );

            $msg = [...$msg, ...$this->mapReasoningReplay($message)];
        }

        $chatMessages[] = $msg;
    }

    /**
     * Map the reasoning of a tool call turn back under the field the server returned it in.
     *
     * @return array<string, mixed>
     */
    protected function mapReasoningReplay(AssistantMessage $message): array
    {
        $block = collect($message->replayBlocks)->firstWhere('type', 'reasoning');

        return $block === null ? [] : Arr::except($block, 'type');
    }

    /**
     * Map a tool result message to Chat Completions format.
     *
     * @param array<int, array<string, mixed>> $chatMessages
     */
    protected function mapToolResultMessage(ToolResultMessage|Message $message, array &$chatMessages): void
    {
        if (! $message instanceof ToolResultMessage) {
            return;
        }

        foreach ($message->toolResults as $toolResult) {
            $chatMessages[] = [
                'role' => 'tool',
                'tool_call_id' => $this->mapToolCallId($toolResult->resultId ?? $toolResult->id),
                'content' => $toolResult->text(),
            ];
        }
    }

    /**
     * Serialize a tool call DTO to Chat Completions array format.
     *
     * @return array<string, mixed>
     */
    protected function serializeToolCallToChat(ToolCall $toolCall): array
    {
        return [
            'id' => $this->mapToolCallId($toolCall->resultId ?? $toolCall->id),
            'type' => 'function',
            'function' => [
                'name' => $toolCall->name,
                'arguments' => json_encode((object) $toolCall->arguments),
            ],
        ];
    }

    /**
     * Map a tool call or result ID to the provider's wire format.
     */
    protected function mapToolCallId(string $id): string
    {
        return $id;
    }
}
