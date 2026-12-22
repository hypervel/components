<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Mistral\Concerns;

use Hypervel\Ai\Concerns\JoinsReasoning;
use Hypervel\Ai\Exceptions\ProviderResponseException;
use Hypervel\Ai\Gateway\Concerns\DecodesStructuredOutput;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;

use function array_filter;
use function array_map;
use function implode;
use function is_array;
use function json_decode;
use function sprintf;

trait ParsesTextResponses
{
    use DecodesStructuredOutput;
    use JoinsReasoning;

    /**
     * Validate the Mistral response data.
     *
     * @param array<string, mixed> $data
     *
     * @throws ProviderResponseException
     */
    protected function validateTextResponse(array $data): void
    {
        if (! $data || isset($data['error']) || ($data['object'] ?? null) === 'error') {
            throw new ProviderResponseException(sprintf(
                'Mistral Error: [%s] %s',
                $data['error']['type'] ?? $data['type'] ?? 'unknown',
                $data['error']['message'] ?? $data['message'] ?? 'Unknown Mistral error.',
            ));
        }
    }

    /**
     * Parse the Mistral response data into a single step response.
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

        $content = $message['content'] ?? '';
        $text = $this->extractContentText($content);
        $rawToolCalls = $message['tool_calls'] ?? [];

        $toolCalls = array_map(fn (array $toolCall): ToolCall => new ToolCall(
            $toolCall['id'] ?? '',
            $toolCall['function']['name'] ?? '',
            json_decode($toolCall['function']['arguments'] ?? '{}', true) ?? [],
            $toolCall['id'] ?? null,
        ), $rawToolCalls);

        return new StepResponse(
            text: $text,
            toolCalls: $toolCalls,
            finishReason: $this->extractFinishReason($choice),
            usage: $this->extractUsage($data),
            meta: new Meta($provider->name(), $model),
            structured: $structured ? $this->decodeStructuredOutput($text) : null,
            reasoning: $this->extractReasoning($content),
        );
    }

    /**
     * Extract the reasoning text from the thinking chunks of a message content value.
     */
    protected function extractReasoning(mixed $content): string
    {
        if (! is_array($content)) {
            return '';
        }

        return static::joinReasoning(array_map(
            fn (array $chunk): string => $this->extractContentText($chunk['thinking'] ?? []),
            array_filter($content, fn (mixed $chunk): bool => is_array($chunk) && ($chunk['type'] ?? '') === 'thinking'),
        ));
    }

    /**
     * Extract the text from a message content value, which may be a list of content chunks.
     */
    protected function extractContentText(mixed $content): string
    {
        if (! is_array($content)) {
            return (string) $content;
        }

        return implode('', array_map(
            fn (mixed $chunk): string => is_array($chunk) ? (string) ($chunk['text'] ?? '') : (string) $chunk,
            $content,
        ));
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
            cacheReadInputTokens: $usage['prompt_tokens_details']['cached_tokens'] ?? null,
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
            'length', 'model_length' => FinishReason::Length,
            'content_filter' => FinishReason::ContentFilter,
            'error' => FinishReason::Error,
            default => FinishReason::Unknown,
        };
    }
}
