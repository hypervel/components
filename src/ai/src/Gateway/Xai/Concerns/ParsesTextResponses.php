<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Xai\Concerns;

use Hypervel\Ai\Concerns\JoinsReasoning;
use Hypervel\Ai\Exceptions\ProviderResponseException;
use Hypervel\Ai\Gateway\Concerns\DecodesStructuredOutput;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\ProviderToolCall;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\Data\UrlCitation;
use Hypervel\Support\Collection;

use function array_filter;
use function array_map;
use function array_values;
use function is_array;
use function json_decode;
use function sprintf;
use function str_ends_with;

trait ParsesTextResponses
{
    use DecodesStructuredOutput;
    use JoinsReasoning;

    /**
     * Validate the xAI response data.
     *
     * @param array<string, mixed> $data
     *
     * @throws ProviderResponseException
     */
    protected function validateTextResponse(array $data): void
    {
        if (! $data || isset($data['error'])) {
            throw new ProviderResponseException(
                sprintf(
                    'xAI Error: [%s] %s',
                    $data['error']['type'] ?? $data['error']['code'] ?? 'unknown',
                    $data['error']['message'] ?? 'Unknown xAI error.',
                ),
                usage: isset($data['usage']) ? $this->extractUsage($data) : null,
            );
        }

        if (($data['status'] ?? '') === 'failed') {
            throw new ProviderResponseException(
                'xAI Error: [unknown] The response failed without an error message.',
                usage: isset($data['usage']) ? $this->extractUsage($data) : null,
            );
        }
    }

    /**
     * Parse a single xAI response into a StepResponse.
     *
     * @param array<string, mixed> $data
     */
    protected function parseTextResponse(
        array $data,
        Provider $provider,
        bool $structured,
    ): StepResponse {
        $output = $data['output'] ?? [];
        $model = $data['model'] ?? '';

        $text = $this->extractText($output);
        $citations = $this->extractCitations($output);
        $usage = $this->extractUsage($data);
        $finishReason = $this->extractFinishReason($data);

        $mappedToolCalls = $this->mapToolCallsWithReasoning($output);

        return new StepResponse(
            text: $text,
            toolCalls: $mappedToolCalls,
            finishReason: $finishReason,
            usage: $usage,
            meta: new Meta($provider->name(), $model, $citations),
            structured: $structured ? $this->decodeStructuredOutput($text) : null,
            continuationToken: $data['id'] ?? null,
            reasoning: $this->extractReasoning($output),
            providerToolCalls: $this->extractProviderToolCalls($output),
        );
    }

    /**
     * Extract the text content from the output array.
     *
     * @param array<int, array<string, mixed>> $output
     */
    protected function extractText(array $output): string
    {
        $text = '';

        foreach ($output as $item) {
            if (($item['type'] ?? '') !== 'message') {
                continue;
            }

            foreach ($item['content'] ?? [] as $content) {
                if (($content['type'] ?? '') === 'output_text') {
                    $text .= $content['text'] ?? '';
                }
            }
        }

        return $text;
    }

    /**
     * Extract citations from the output array.
     *
     * @param array<int, array<string, mixed>> $output
     * @return Collection<int, UrlCitation>
     */
    protected function extractCitations(array $output): Collection
    {
        $citations = new Collection;

        foreach ($output as $item) {
            if (($item['type'] ?? '') !== 'message') {
                continue;
            }

            foreach ($item['content'] ?? [] as $content) {
                foreach ($content['annotations'] ?? [] as $annotation) {
                    if (($annotation['type'] ?? '') === 'url_citation') {
                        $citations->push(new UrlCitation(
                            $annotation['url'] ?? '',
                            $annotation['title'] ?? null,
                            isset($annotation['start_index']) ? (int) $annotation['start_index'] : null,
                            isset($annotation['end_index']) ? (int) $annotation['end_index'] : null,
                        ));
                    }
                }
            }
        }

        return $citations->values();
    }

    /**
     * Extract the provider-hosted tool items from the output array.
     *
     * @param array<int, array<string, mixed>> $output
     * @return array<int, ProviderToolCall>
     */
    protected function extractProviderToolCalls(array $output): array
    {
        return array_values(array_map(
            fn (array $item): ProviderToolCall => new ProviderToolCall($item['id'] ?? '', $item['type'], $item),
            array_filter($output, fn (mixed $item): bool => is_array($item)
                && ($item['type'] ?? '') !== 'function_call'
                && str_ends_with((string) ($item['type'] ?? ''), '_call')),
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
        $reasoningTokens = $usage['output_tokens_details']['reasoning_tokens'] ?? null;

        return new TextUsage(
            inputTokens: $usage['input_tokens'] ?? 0,
            outputTokens: ($usage['output_tokens'] ?? 0) + ($reasoningTokens ?? 0),
            cacheReadInputTokens: $usage['input_tokens_details']['cached_tokens'] ?? null,
            reasoningTokens: $reasoningTokens,
        );
    }

    /**
     * Extract and map the finish reason from the xAI response.
     *
     * @param array<string, mixed> $data
     */
    protected function extractFinishReason(array $data): FinishReason
    {
        // A completed output item does not make an incomplete response successful.
        if (($data['status'] ?? '') === 'incomplete') {
            return FinishReason::Length;
        }

        /** @var array<array-key, mixed> $output */
        $output = $data['output'] ?? [];
        $lastOutput = [];

        foreach ($output as $item) {
            if (! is_array($item)) {
                continue;
            }

            $itemType = $item['type'] ?? '';

            if ($itemType === 'function_call' && ($item['status'] ?? $data['status'] ?? '') === 'completed') {
                return FinishReason::ToolCalls;
            }

            if ($itemType !== 'reasoning') {
                $lastOutput = $item;
            }
        }

        $status = $lastOutput['status'] ?? $data['status'] ?? '';
        $type = $lastOutput['type'] ?? '';

        return match ($status) {
            'incomplete' => FinishReason::Length,
            'failed' => FinishReason::Error,
            'completed' => match ($type) {
                'message' => FinishReason::Stop,
                default => str_ends_with((string) $type, '_call') ? FinishReason::ToolCalls : FinishReason::Unknown,
            },
            default => FinishReason::Unknown,
        };
    }

    /**
     * Extract the reasoning text from the output array.
     *
     * @param array<int, array<string, mixed>> $output
     */
    protected function extractReasoning(array $output): string
    {
        return static::joinReasoning(
            (new Collection($output))
                ->where('type', 'reasoning')
                ->flatMap(fn (array $item): array => [
                    (new Collection($item['summary'] ?? []))->pluck('text')->implode(''),
                    (new Collection($item['content'] ?? []))->pluck('text')->implode(''),
                ])
        );
    }

    /**
     * Map tool calls with their associated reasoning blocks.
     *
     * @param array<int, array<string, mixed>> $output
     * @return array<ToolCall>
     */
    protected function mapToolCallsWithReasoning(array $output): array
    {
        $toolCalls = [];
        $latestReasoning = null;

        foreach ($output as $item) {
            $type = $item['type'] ?? '';

            if ($type === 'reasoning') {
                $latestReasoning = $item;

                continue;
            }

            if ($type === 'function_call' && ($item['status'] ?? 'completed') === 'completed') {
                $toolCalls[] = new ToolCall(
                    $item['id'] ?? '',
                    $item['name'] ?? '',
                    json_decode($item['arguments'] ?? '{}', true) ?? [],
                    $item['call_id'] ?? null,
                    $latestReasoning ? ($latestReasoning['id'] ?? null) : null,
                    $latestReasoning ? ($latestReasoning['summary'] ?? null) : null,
                );
            }
        }

        return $toolCalls;
    }
}
