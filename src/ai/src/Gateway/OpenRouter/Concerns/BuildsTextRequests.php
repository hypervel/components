<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenRouter\Concerns;

use Hypervel\Ai\Attributes\CacheInstructions;
use Hypervel\Ai\Attributes\CacheMessages;
use Hypervel\Ai\Attributes\Strict;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Gateway\StepContext;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\ObjectSchema;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\ToolChoice;
use Hypervel\JsonSchema\Types\Type;
use Hypervel\Support\Arr;
use InvalidArgumentException;

use function array_filter;
use function array_key_last;
use function array_merge;
use function is_null;
use function is_string;

trait BuildsTextRequests
{
    /**
     * Build the request body for the current text generation step.
     *
     * @param array<int, Message> $messages
     * @param array<int, ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildStepBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        StepContext $stepContext,
    ): array {
        return $this->buildTextRequestBody($provider, $model, $instructions, $messages, $tools, $schema, $options);
    }

    /**
     * Build the request body for the Chat Completions API.
     *
     * @param array<int, Message> $messages
     * @param array<int, ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildTextRequestBody(
        Provider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
    ): array {
        $body = [
            'model' => $model,
            'messages' => $this->mapMessagesToChat($messages, $instructions),
        ];

        if (filled($tools)) {
            $mappedTools = $this->mapTools($tools, $provider);

            if (filled($mappedTools)) {
                $body['tool_choice'] = $options?->toolChoice instanceof ToolChoice
                    ? $this->mapToolChoice($options->toolChoice)
                    : 'auto';
                $body['tools'] = $mappedTools;
            }
        }

        if (filled($schema)) {
            $body['response_format'] = $this->buildResponseFormat($schema, Strict::isAppliedTo($options?->agent));
        }

        if (! is_null($options?->maxTokens)) {
            $body['max_tokens'] = $options->maxTokens;
        }

        $body = array_merge($body, Arr::whereNotNull([
            'temperature' => $options?->temperature,
            'top_p' => $options?->topP,
        ]));

        $providerOptions = $options?->providerOptions($provider->driver());

        if (filled($providerOptions)) {
            $body = array_merge($body, $providerOptions);
        }

        return $this->applyPromptCacheBreakpoints($body, $options);
    }

    /**
     * Stamp the requested cache breakpoints onto the final request body.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function applyPromptCacheBreakpoints(array $body, ?TextGenerationOptions $options): array
    {
        $this->ensureValidPromptCacheOrder($body, $options);

        if (($cacheMessages = $this->messagesCache($body, $options)) instanceof CacheMessages) {
            $body['cache_control'] = $this->cacheControl($cacheMessages->ttl);
        }

        if (! $options?->cacheInstructions instanceof CacheInstructions
            || ($body['messages'][0]['role'] ?? null) !== 'system') {
            return $body;
        }

        $content = $body['messages'][0]['content'];

        $content = is_string($content)
            ? [['type' => 'text', 'text' => $content]]
            : $content;

        $content[array_key_last($content)]['cache_control'] = $this->cacheControl($options->cacheInstructions->ttl);

        $body['messages'][0]['content'] = $content;

        return $body;
    }

    /**
     * Ensure longer-lived cache breakpoints precede shorter-lived breakpoints.
     *
     * @param array<string, mixed> $body
     */
    protected function ensureValidPromptCacheOrder(array $body, ?TextGenerationOptions $options): void
    {
        if (($body['messages'][0]['role'] ?? null) !== 'system'
            || ! $options?->cacheInstructions instanceof CacheInstructions
            || $options->cacheInstructions->ttl === '1h') {
            return;
        }

        if ($this->messagesCache($body, $options)?->ttl === '1h') {
            throw new InvalidArgumentException('A one-hour messages cache requires the instructions cache to also use a one-hour TTL.');
        }

        if (($body['cache_control']['ttl'] ?? null) === '1h') {
            throw new InvalidArgumentException('A one-hour automatic cache requires all explicit cache breakpoints to also use a one-hour TTL.');
        }
    }

    /**
     * Get the messages cache, unless a top-level cache control from provider options replaces it.
     *
     * @param array<string, mixed> $body
     */
    protected function messagesCache(array $body, ?TextGenerationOptions $options): ?CacheMessages
    {
        return isset($body['cache_control']) ? null : $options?->cacheMessages;
    }

    /**
     * Build the cache control block for the given TTL.
     *
     * @return array<string, string>
     */
    protected function cacheControl(?string $ttl): array
    {
        return array_filter(['type' => 'ephemeral', 'ttl' => $ttl]);
    }

    /**
     * Build the response format options for structured output.
     *
     * @param array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildResponseFormat(array $schema, bool $strict): array
    {
        $objectSchema = new ObjectSchema($schema, strict: $strict);

        $schemaArray = $objectSchema->toSchema();

        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => $schemaArray['name'] ?? 'schema_definition',
                'schema' => Arr::except($schemaArray, ['name']),
                'strict' => $strict,
            ],
        ];
    }
}
