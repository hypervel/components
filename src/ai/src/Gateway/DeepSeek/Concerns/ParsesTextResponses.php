<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\DeepSeek\Concerns;

use Hypervel\Ai\Exceptions\ProviderResponseException;
use Hypervel\Ai\Gateway\Concerns\DecodesStructuredOutput;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;

use function array_map;
use function json_decode;
use function sprintf;

trait ParsesTextResponses
{
    use DecodesStructuredOutput;

    /**
     * Validate the DeepSeek response data.
     *
     * @param array<string, mixed> $data
     *
     * @throws ProviderResponseException
     */
    protected function validateTextResponse(array $data): void
    {
        if (! $data || isset($data['error'])) {
            throw new ProviderResponseException(sprintf(
                'DeepSeek Error: [%s] %s',
                $data['error']['type'] ?? 'unknown',
                $data['error']['message'] ?? 'Unknown DeepSeek error.',
            ));
        }
    }

    /**
     * Parse the DeepSeek response data into a single step response.
     *
     * DeepSeek thinking-mode responses can include `reasoning_content` on each
     * choice's message. We capture it into `replayBlocks`; the message
     * mapper only replays it for assistant messages that include tool calls.
     *
     * @param array<string, mixed> $data
     */
    protected function parseTextResponse(
        array $data,
        Provider $provider,
        bool $structured,
    ): StepResponse {
        $choice = $data['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $model = $data['model'] ?? '';

        $text = $message['content'] ?? '';
        $rawToolCalls = $message['tool_calls'] ?? [];

        $mappedToolCalls = array_map(fn (array $toolCall): ToolCall => new ToolCall(
            $toolCall['id'] ?? '',
            $toolCall['function']['name'] ?? '',
            json_decode($toolCall['function']['arguments'] ?? '{}', true) ?? [],
            $toolCall['id'] ?? null,
        ), $rawToolCalls);

        $replayBlocks = filled($message['reasoning_content'] ?? null)
            ? [['type' => 'reasoning', 'reasoning_content' => $message['reasoning_content']]]
            : [];

        return new StepResponse(
            text: $text,
            toolCalls: $mappedToolCalls,
            finishReason: $this->extractFinishReason($choice),
            usage: $this->extractUsage($data),
            meta: new Meta($provider->name(), $model),
            structured: $structured ? $this->decodeStructuredOutput($text) : null,
            replayBlocks: $replayBlocks,
            reasoning: (string) ($message['reasoning_content'] ?? ''),
        );
    }

    /**
     * Extract usage data from the response.
     *
     * @param array<string, mixed> $data
     */
    protected function extractUsage(array $data): TextUsage
    {
        $usage = $data['usage'] ?? [];

        return new TextUsage(
            inputTokens: $usage['prompt_tokens'] ?? 0,
            outputTokens: $usage['completion_tokens'] ?? 0,
            cacheReadInputTokens: $usage['prompt_cache_hit_tokens'] ?? null,
            reasoningTokens: $usage['completion_tokens_details']['reasoning_tokens'] ?? null,
        );
    }

    /**
     * Extract and map the finish reason from the response.
     *
     * @param array<string, mixed> $choice
     */
    protected function extractFinishReason(array $choice): FinishReason
    {
        return match ($choice['finish_reason'] ?? '') {
            'stop' => FinishReason::Stop,
            'tool_calls' => FinishReason::ToolCalls,
            'length' => FinishReason::Length,
            'content_filter' => FinishReason::ContentFilter,
            'insufficient_system_resource', 'aborted' => FinishReason::Error,
            default => FinishReason::Unknown,
        };
    }
}
