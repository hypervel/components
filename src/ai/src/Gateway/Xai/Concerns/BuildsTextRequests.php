<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Xai\Concerns;

use Hypervel\Ai\Attributes\Strict;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Gateway\StepContext;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\ObjectSchema;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\ToolChoice;
use Hypervel\JsonSchema\Types\Type;
use Hypervel\Support\Arr;

use function array_merge;
use function end;
use function is_null;

trait BuildsTextRequests
{
    /**
     * Build the request body for the xAI Responses API.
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
        $input = $this->mapMessagesToInput($messages, $instructions);

        $body = ['model' => $model, 'input' => $input];

        return $this->mergeSharedResponsesRequestOptions($body, $tools, $schema, $options, $provider);
    }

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
        return $stepContext->continuationToken
            ? $this->buildContinuationBody($stepContext->continuationToken, $model, $messages, $tools, $provider, $schema, $options)
            : $this->buildTextRequestBody($provider, $model, $instructions, $messages, $tools, $schema, $options);
    }

    /**
     * Build a lightweight continuation body using previous_response_id.
     *
     * Only sends tool results as input instead of replaying the full conversation.
     *
     * @param array<int, Message> $messages
     * @param array<int, ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildContinuationBody(
        string $previousResponseId,
        string $model,
        array $messages,
        array $tools,
        Provider $provider,
        ?array $schema,
        ?TextGenerationOptions $options = null,
    ): array {
        $body = [
            'model' => $model,
            'previous_response_id' => $previousResponseId,
            'input' => $this->extractToolResultsInput($messages),
        ];

        return $this->mergeSharedResponsesRequestOptions($body, $tools, $schema, $options, $provider);
    }

    /**
     * Apply options shared by full requests and previous_response_id continuations.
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
            $body['tool_choice'] = $options?->toolChoice instanceof ToolChoice
                ? $this->mapToolChoice($options->toolChoice)
                : 'auto';
            $body['tools'] = $this->mapTools($tools, $provider);
        }

        if (filled($schema)) {
            $body['text'] = $this->buildSchemaFormat($schema, Strict::isAppliedTo($options?->agent));
        }

        if (! is_null($options?->maxTokens)) {
            $body['max_output_tokens'] = $options->maxTokens;
        }

        $body = array_merge($body, Arr::whereNotNull([
            'temperature' => $options?->temperature,
            'top_p' => $options?->topP,
        ]));

        $providerOptions = $options?->providerOptions($provider->driver());

        if (filled($providerOptions)) {
            return array_merge($body, $providerOptions);
        }

        return $body;
    }

    /**
     * Map a tool choice to the xAI Responses tool_choice shape.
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
     * Extract tool result items from the trailing ToolResultMessage for a continuation request.
     *
     * @param array<int, Message> $messages
     * @return list<array<string, mixed>>
     */
    protected function extractToolResultsInput(array $messages): array
    {
        $input = [];

        $lastMessage = end($messages);

        if ($lastMessage instanceof ToolResultMessage) {
            foreach ($lastMessage->toolResults as $toolResult) {
                $input[] = [
                    'type' => 'function_call_output',
                    'call_id' => $toolResult->resultId ?? $toolResult->id,
                    'output' => $toolResult->text(),
                ];
            }
        }

        return $input;
    }

    /**
     * Build the text format options for structured output.
     *
     * @param array<string, Type> $schema
     * @return array<string, mixed>
     */
    protected function buildSchemaFormat(array $schema, bool $strict): array
    {
        $objectSchema = new ObjectSchema($schema, strict: $strict);

        $schemaArray = $objectSchema->toSchema();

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
