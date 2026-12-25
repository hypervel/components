<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Anthropic\Concerns;

use Hypervel\Ai\Attributes\CacheInstructions;
use Hypervel\Ai\Attributes\CacheMessages;
use Hypervel\Ai\Attributes\CacheToolDefinitions;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Gateway\Anthropic\AnthropicSchemaSanitizer;
use Hypervel\Ai\Gateway\StepContext;
use Hypervel\Ai\Gateway\StepResponse;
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
use function array_key_exists;
use function array_key_last;
use function array_keys;
use function array_merge;
use function array_reverse;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;

trait BuildsTextRequests
{
    /**
     * Build the request body for the Anthropic Messages API.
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
            'messages' => $this->mapMessages($messages),
            'max_tokens' => $options->maxTokens ?? 64_000,
        ];

        $providerOptions = $this->resolveProviderOptions($options, $provider) ?? [];

        if (filled($instructions)) {
            $body['system'] = $instructions;
        }

        $mappedTools = filled($tools) ? $this->mapTools($tools, $provider) : [];

        if (filled($schema) && $this->supportsNativeStructuredOutput($provider)) {
            $body['output_config'] = [
                'format' => [
                    'type' => 'json_schema',
                    'schema' => AnthropicSchemaSanitizer::sanitize(
                        (new ObjectSchema($schema))->toSchema()
                    ),
                ],
            ];

            if (filled($mappedTools)) {
                $body['tools'] = $mappedTools;
                $body['tool_choice'] = $this->resolveToolChoice(null, $tools, $providerOptions, $options?->toolChoice);
            }
        } else {
            if (filled($schema)) {
                $mappedTools[] = $this->buildStructuredOutputTool($schema);
            }

            if (filled($mappedTools)) {
                $body['tools'] = $mappedTools;
                $body['tool_choice'] = $this->resolveToolChoice($schema, $tools, $providerOptions, $options?->toolChoice);
            }
        }

        if (isset($body['output_config'], $providerOptions['output_config'])) {
            $providerOptions['output_config'] = array_merge($body['output_config'], $providerOptions['output_config']);
        }

        if ($this->supportsSamplingParameters($model)) {
            $body = array_merge($body, Arr::whereNotNull([
                'temperature' => $options?->temperature,
                'top_p' => $options?->temperature === null ? $options?->topP : null,
            ]));
        }

        return $this->applyPromptCacheBreakpoints(array_merge($body, $providerOptions), $options);
    }

    /**
     * Resolve the provider options the agent and prompt set for this provider.
     *
     * @return null|array<string, mixed>
     */
    protected function resolveProviderOptions(?TextGenerationOptions $options, Provider $provider): ?array
    {
        return $options?->providerOptions($provider->driver());
    }

    /**
     * Run the step in the code execution container the previous step used.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function withContainer(array $body, StepContext $stepContext): array
    {
        if (blank($stepContext->continuationToken)) {
            return $body;
        }

        if (is_array($body['container'] ?? null)) {
            $body['container']['id'] ??= $stepContext->continuationToken;
        } else {
            $body['container'] ??= $stepContext->continuationToken;
        }

        return $body;
    }

    /**
     * Keep the container the request ran in when the response doesn't name one.
     *
     * Anthropic only returns the container when the step runs code, so a step that only calls local tools would
     * otherwise drop it, and the next code step would start in a new container without the earlier files.
     *
     * @param array<string, mixed> $body
     */
    protected function withRequestContainer(StepResponse $step, array $body): StepResponse
    {
        $container = $body['container'] ?? null;

        $step->continuationToken ??= is_array($container) ? ($container['id'] ?? null) : $container;

        return $step;
    }

    /**
     * Stream each function tool's input as Claude writes it, rather than once each parameter is complete.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    protected function withEagerInputStreaming(array $body): array
    {
        foreach ($body['tools'] ?? [] as $index => $tool) {
            // The synthetic structured-output tool is never streamed to clients, so it keeps Anthropic's input validation.
            if (! isset($tool['type']) && $tool['name'] !== 'output_structured_data') {
                $body['tools'][$index]['eager_input_streaming'] ??= true;
            }
        }

        return $body;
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

        if (isset($body['system']) && $options?->cacheInstructions instanceof CacheInstructions) {
            $system = is_string($body['system'])
                ? [['type' => 'text', 'text' => $body['system']]]
                : $body['system'];

            $system[array_key_last($system)]['cache_control'] = $this->cacheControl($options->cacheInstructions->ttl);

            $body['system'] = $system;
        }

        if (isset($body['tools']) && $options?->cacheToolDefinitions instanceof CacheToolDefinitions) {
            // Deferred tools are excluded from the cached prefix and cannot carry a breakpoint.
            foreach (array_reverse(array_keys($body['tools'])) as $index) {
                if (! ($body['tools'][$index]['defer_loading'] ?? false)) {
                    $body['tools'][$index]['cache_control'] = $this->cacheControl($options->cacheToolDefinitions->ttl);

                    break;
                }
            }
        }

        return $body;
    }

    /**
     * Ensure longer-lived cache breakpoints precede shorter-lived breakpoints.
     *
     * @param array<string, mixed> $body
     */
    protected function ensureValidPromptCacheOrder(array $body, ?TextGenerationOptions $options): void
    {
        $cachesInstructions = isset($body['system']) && $options?->cacheInstructions instanceof CacheInstructions;
        $cachesTools = isset($body['tools']) && $options?->cacheToolDefinitions instanceof CacheToolDefinitions;

        if ($cachesInstructions && $cachesTools
            && $options->cacheInstructions->ttl === '1h'
            && $options->cacheToolDefinitions->ttl !== '1h') {
            throw new InvalidArgumentException('A one-hour instructions cache requires the tool definitions cache to also use a one-hour TTL.');
        }

        if (! ($cachesInstructions && $options->cacheInstructions->ttl !== '1h')
            && ! ($cachesTools && $options->cacheToolDefinitions->ttl !== '1h')) {
            return;
        }

        if ($this->messagesCache($body, $options)?->ttl === '1h') {
            throw new InvalidArgumentException('A one-hour messages cache requires the instructions and tool definitions caches to also use a one-hour TTL.');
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
     * Determine if the model accepts temperature and top_p.
     */
    protected function supportsSamplingParameters(string $model): bool
    {
        return (bool) preg_match('/^claude-(3-|(opus|sonnet|haiku)-4(-[0-6])?(-\d{8})?$)/', $model);
    }

    /**
     * Determine the tool_choice strategy for the request.
     *
     * @param null|array<string, Type> $schema
     * @param array<int, ProviderTool|Tool> $tools
     * @param array<string, mixed> $providerOptions
     * @return array<string, mixed>
     */
    protected function resolveToolChoice(?array $schema, array $tools, array $providerOptions, ?ToolChoice $toolChoice = null): array
    {
        $manualThinking = ($providerOptions['thinking']['type'] ?? null) === 'enabled';

        if (filled($schema)) {
            if ($manualThinking) {
                return ['type' => 'auto'];
            }

            return filled($tools)
                ? ['type' => 'any']
                : ['type' => 'tool', 'name' => 'output_structured_data'];
        }

        if (! $toolChoice instanceof ToolChoice) {
            return ['type' => 'auto'];
        }

        if ($manualThinking && in_array($toolChoice->mode, [ToolChoice::required, ToolChoice::tool], true)) {
            throw new InvalidArgumentException(
                'Anthropic cannot force tool use while extended thinking is enabled. Use ToolChoice::auto or ToolChoice::none, or disable thinking.'
            );
        }

        return match ($toolChoice->mode) {
            ToolChoice::auto => ['type' => 'auto'],
            ToolChoice::none => ['type' => 'none'],
            ToolChoice::required => ['type' => 'any'],
            ToolChoice::tool => ['type' => 'tool', 'name' => $toolChoice->toolName],
        };
    }

    /**
     * Determine if the provider supports native structured output via output_config.
     */
    protected function supportsNativeStructuredOutput(Provider $provider): bool
    {
        $config = $provider->additionalConfiguration();

        if (array_key_exists('use_native_structured_output', $config)) {
            return (bool) $config['use_native_structured_output'];
        }

        return true;
    }

    /**
     * Build the synthetic tool definition for structured output.
     *
     * @param array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildStructuredOutputTool(array $schema): array
    {
        $schemaArray = (new ObjectSchema($schema))->toSchema();

        return [
            'name' => 'output_structured_data',
            'description' => 'Output the structured data matching the required schema.',
            'input_schema' => [
                'type' => 'object',
                'properties' => (object) ($schemaArray['properties'] ?? []),
                'required' => $schemaArray['required'] ?? [],
            ],
        ];
    }
}
