<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Ollama\Concerns;

use Hypervel\Ai\Exceptions\ProviderResponseException;
use Hypervel\Ai\Gateway\Concerns\DecodesStructuredOutput;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Support\Str;

use function array_map;
use function is_array;
use function json_decode;
use function sprintf;

trait ParsesTextResponses
{
    use DecodesStructuredOutput;

    /**
     * Validate the Ollama response data.
     *
     * @param array<string, mixed> $data
     *
     * @throws ProviderResponseException
     */
    protected function validateTextResponse(array $data): void
    {
        if (! $data || isset($data['error'])) {
            throw new ProviderResponseException(sprintf(
                'Ollama Error: %s',
                $data['error'] ?? 'Unknown Ollama error.',
            ));
        }
    }

    /**
     * Parse the Ollama response data into a single step response.
     *
     * @param array<string, mixed> $data
     */
    protected function parseTextResponse(
        array $data,
        Provider $provider,
        bool $structured,
    ): StepResponse {
        $message = $data['message'] ?? [];
        $model = $data['model'] ?? '';

        $text = $message['content'] ?? '';
        $rawToolCalls = $message['tool_calls'] ?? [];
        $thinking = (string) ($message['thinking'] ?? '');

        $mappedToolCalls = array_map($this->mapToolCall(...), $rawToolCalls);

        $finishReason = $this->extractFinishReason($data);

        // Ollama reports stop alongside complete tool calls; a length stop truncated the response, so its calls must not run.
        if ($finishReason === FinishReason::Stop && $mappedToolCalls !== []) {
            $finishReason = FinishReason::ToolCalls;
        }

        return new StepResponse(
            text: $text,
            toolCalls: $mappedToolCalls,
            finishReason: $finishReason,
            usage: $this->extractUsage($data),
            meta: new Meta($provider->name(), $model),
            structured: $structured ? $this->decodeStructuredOutput($text) : null,
            reasoning: $thinking,
            replayBlocks: $this->thinkingReplayBlocks($thinking),
        );
    }

    /**
     * Get the step's thinking to replay with its tool calls, since thinking models expect it back within the turn.
     *
     * @return array<int, array{type: string, thinking: string}>
     */
    protected function thinkingReplayBlocks(string $thinking): array
    {
        return $thinking === '' ? [] : [['type' => 'reasoning', 'thinking' => $thinking]];
    }

    /**
     * Parse tool call arguments, handling both array and JSON string formats.
     *
     * @return array<array-key, mixed>
     */
    protected function parseToolArguments(mixed $arguments): array
    {
        if (is_array($arguments)) {
            return $arguments;
        }

        return json_decode($arguments ?? '{}', true) ?? [];
    }

    /**
     * Map an Ollama tool call to a tool call.
     *
     * @param array<string, mixed> $toolCall
     */
    protected function mapToolCall(array $toolCall): ToolCall
    {
        $id = $toolCall['id'] ?? (string) Str::uuid7();

        return new ToolCall(
            id: $id,
            name: $toolCall['function']['name'] ?? '',
            arguments: $this->parseToolArguments($toolCall['function']['arguments'] ?? []),
            resultId: $toolCall['id'] ?? null,
        );
    }

    /**
     * Extract usage data from the Ollama response.
     *
     * @param array<string, mixed> $data
     */
    protected function extractUsage(array $data): TextUsage
    {
        return new TextUsage(
            inputTokens: $data['prompt_eval_count'] ?? 0,
            outputTokens: $data['eval_count'] ?? 0,
            cacheReadInputTokens: $data['prompt_eval_cached_count'] ?? null,
        );
    }

    /**
     * Extract and map the finish reason from the Ollama response.
     *
     * @param array<string, mixed> $data
     */
    protected function extractFinishReason(array $data): FinishReason
    {
        return match ($data['done_reason'] ?? '') {
            'stop' => FinishReason::Stop,
            'tool_calls' => FinishReason::ToolCalls,
            'length' => FinishReason::Length,
            default => FinishReason::Unknown,
        };
    }
}
