<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenAi\Concerns;

use Hypervel\Ai\Attributes\Strict;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\ObjectSchema;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\Responses\Data\ToolResult;
use Hypervel\Ai\ToolChoice;
use Hypervel\JsonSchema\Types\Type;
use Hypervel\Support\Arr;

use function array_merge;
use function array_unique;
use function array_values;
use function end;
use function filter_var;
use function str_starts_with;

trait BuildsTextRequests
{
    /**
     * Build the request body for the OpenAI Responses API.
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
            'input' => $this->mapMessagesToInput($messages, $instructions, $provider),
        ];

        return $this->mergeSharedResponsesRequestOptions($body, $tools, $schema, $options, $provider);
    }

    /**
     * Build the request body for a stateful Responses API continuation.
     *
     * @param array<int, Message> $messages
     * @param array<int, ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildContinuationBody(
        Provider $provider,
        string $model,
        string $continuationToken,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options = null,
    ): array {
        $body = [
            'model' => $model,
            'previous_response_id' => $continuationToken,
            'input' => $this->extractToolResultsInput($messages),
        ];

        return $this->mergeSharedResponsesRequestOptions($body, $tools, $schema, $options, $provider);
    }

    /**
     * Extract the latest tool results for a stateful continuation request.
     *
     * @param array<int, Message> $messages
     * @return array<int, array<string, mixed>>
     */
    protected function extractToolResultsInput(array $messages): array
    {
        $lastMessage = end($messages);

        if (! $lastMessage instanceof ToolResultMessage) {
            return [];
        }

        return collect($lastMessage->toolResults)
            ->map(fn (ToolResult $toolResult): array => [
                'type' => 'function_call_output',
                'call_id' => $toolResult->resultId ?? $toolResult->id,
                'output' => $toolResult->text(),
            ])
            ->all();
    }

    /**
     * Merge shared Responses API options onto the given request body.
     *
     * @param array<string, mixed> $body
     * @param array<int, ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function mergeSharedResponsesRequestOptions(
        array $body,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        Provider $provider,
    ): array {
        if (filled($tools)) {
            $mappedTools = $this->mapTools($tools, $provider, $this->isStateless($provider));

            if (filled($mappedTools)) {
                $body['tool_choice'] = $options?->toolChoice instanceof ToolChoice
                    ? $this->mapToolChoice($options->toolChoice)
                    : 'auto';
                $body['tools'] = $mappedTools;
            }
        }

        if (filled($schema)) {
            $body['text'] = $this->buildSchemaFormat($schema, Strict::isAppliedTo($options?->agent));
        }

        if ($options?->maxTokens !== null) {
            $body['max_output_tokens'] = $options->maxTokens;
        }

        $body = array_merge($body, Arr::whereNotNull([
            'temperature' => $options?->temperature,
            'top_p' => $options?->topP,
        ]));

        $providerOptions = $this->resolveProviderOptions($options, $provider);

        if (isset($body['text'], $providerOptions['text'])) {
            $providerOptions['text'] = array_merge($body['text'], $providerOptions['text']);
        }

        if (filled($providerOptions)) {
            $body = array_merge($body, $providerOptions);
        }

        if (($store = $this->storeRequestValue($provider)) !== null) {
            $body['store'] = $store;
        }

        if ($this->isReasoningModel($body['model'] ?? '')) {
            $body['include'] = array_values(array_unique([
                ...($body['include'] ?? []),
                'reasoning.encrypted_content',
            ]));
        }

        return $body;
    }

    /**
     * Resolve the explicit store flag to include on the request body, if any.
     */
    protected function storeRequestValue(Provider $provider): ?bool
    {
        return $this->isStateless($provider) ? false : null;
    }

    /**
     * Resolve the options the agent and prompt set for this provider.
     *
     * @return null|array<string, mixed>
     */
    protected function resolveProviderOptions(?TextGenerationOptions $options, Provider $provider): ?array
    {
        return $options?->providerOptions($provider->driver());
    }

    /**
     * Map a tool choice to the OpenAI Responses tool_choice shape.
     *
     * @return array<string, mixed>|string
     */
    protected function mapToolChoice(ToolChoice $choice): string|array
    {
        return match ($choice->mode) {
            ToolChoice::auto, ToolChoice::none, ToolChoice::required => $choice->mode,
            ToolChoice::tool => [
                'type' => 'function',
                'name' => $choice->toolName,
            ],
        };
    }

    /**
     * Determine if OpenAI should receive full stateless conversation history.
     */
    protected function isStateless(Provider $provider): bool
    {
        return filter_var(
            $provider->additionalConfiguration()['store'] ?? true,
            FILTER_VALIDATE_BOOL,
            FILTER_NULL_ON_FAILURE,
        ) === false;
    }

    /**
     * Determine if the model supports encrypted reasoning content.
     */
    protected function isReasoningModel(string $model): bool
    {
        return (str_starts_with($model, 'gpt-5') && ! str_starts_with($model, 'gpt-5-chat'))
            || str_starts_with($model, 'gpt-6')
            || str_starts_with($model, 'o4-mini')
            || str_starts_with($model, 'o3')
            || str_starts_with($model, 'o1');
    }

    /**
     * Build the text format options for structured output.
     *
     * @param array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildSchemaFormat(array $schema, bool $strict): array
    {
        $schemaArray = (new ObjectSchema($schema, strict: $strict))->toSchema();

        return [
            'format' => [
                'type' => 'json_schema',
                'name' => $schemaArray['name'] ?? 'schema_definition',
                'schema' => Arr::except($schemaArray, ['name']),
                'strict' => $strict,
            ],
        ];
    }
}
