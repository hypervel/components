<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Cohere\Concerns;

use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Gateway\Concerns\ComposesSchemaInstructions;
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
use function array_merge;
use function array_values;

trait BuildsTextRequests
{
    use ComposesSchemaInstructions;

    /**
     * Build the request body for the Cohere Chat API.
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
        $body = ['model' => $model];

        if (filled($tools)) {
            $mappedTools = $this->mapTools($tools, $provider);

            if (filled($mappedTools)) {
                $toolChoice = $options?->toolChoice;

                // Cohere cannot force a specific tool, so a named tool choice only offers that tool and requires a call...
                if ($toolChoice instanceof ToolChoice && $toolChoice->mode === ToolChoice::tool) {
                    $mappedTools = array_values(array_filter(
                        $mappedTools,
                        fn (array $tool): bool => ($tool['function']['name'] ?? null) === $toolChoice->toolName,
                    ));

                    if ($mappedTools === []) {
                        throw new InvalidArgumentException("Tool choice [{$toolChoice->toolName}] does not match any of the available tools.");
                    }
                }

                $body['tools'] = $mappedTools;

                if ($toolChoice instanceof ToolChoice && filled($mappedChoice = $this->mapCohereToolChoice($toolChoice))) {
                    $body['tool_choice'] = $mappedChoice;
                }
            }
        }

        $inlineSchema = filled($body['tools'] ?? null) && filled($schema);

        $body['messages'] = $this->mapMessagesToChat(
            $messages,
            $inlineSchema ? $this->composeInstructions($instructions, $schema) : $instructions,
        );

        if (filled($schema) && ! $inlineSchema) {
            $body['response_format'] = [
                'type' => 'json_object',
                'json_schema' => Arr::except((new ObjectSchema($schema))->toSchema(), ['name']),
            ];
        }

        $body = array_merge($body, Arr::whereNotNull([
            'max_tokens' => $options?->maxTokens,
            'temperature' => $options?->temperature,
            'p' => $options?->topP,
        ]));

        $providerOptions = $options?->providerOptions($provider->driver());

        if (filled($providerOptions)) {
            return array_merge($body, $providerOptions);
        }

        return $body;
    }

    /**
     * Map a tool choice to the Cohere tool_choice value.
     */
    protected function mapCohereToolChoice(ToolChoice $choice): ?string
    {
        return match ($choice->mode) {
            ToolChoice::auto => null,
            ToolChoice::none => 'NONE',
            ToolChoice::required, ToolChoice::tool => 'REQUIRED',
        };
    }
}
