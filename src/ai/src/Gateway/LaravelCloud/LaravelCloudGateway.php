<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\LaravelCloud;

use Generator;
use Hypervel\Ai\Contracts\Gateway\StepTextGateway;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Gateway\StepContext;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Contracts\Events\Dispatcher;

use function array_all;
use function array_any;
use function in_array;
use function is_array;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

class LaravelCloudGateway implements StepTextGateway
{
    protected ?LaravelCloudAnthropicGateway $anthropicGateway = null;

    protected ?LaravelCloudOpenResponsesGateway $openResponsesGateway = null;

    /**
     * Create a Laravel Cloud AI gateway.
     */
    public function __construct(protected Dispatcher $events)
    {
    }

    /**
     * Generate text for a single step through the gateway that serves the model.
     */
    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        return $this->gatewayFor($model)->generateTextStep(
            $provider,
            $model,
            $instructions,
            $messages,
            $tools,
            $schema,
            $options,
            $timeout,
            $stepContext,
        );
    }

    /**
     * Stream text for a single step through the gateway that serves the model.
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        return yield from $this->gatewayFor($model)->generateStreamStep(
            $invocationId,
            $provider,
            $model,
            $instructions,
            $messages,
            $tools,
            $schema,
            $options,
            $timeout,
            $stepContext,
        );
    }

    /**
     * Get the gateway that serves the given model: Claude models use the Messages endpoint and every other model uses Open Responses.
     */
    public function gatewayFor(string $model): StepTextGateway
    {
        if (str_starts_with($model, 'anthropic/') || str_starts_with($model, 'claude-')) {
            return $this->anthropicGateway ??= new LaravelCloudAnthropicGateway($this->events);
        }

        return $this->openResponsesGateway ??= new LaravelCloudOpenResponsesGateway($this->events);
    }

    /**
     * Determine if any of the given replay blocks is a Responses output item rather than an Anthropic content block.
     *
     * @param array<array-key, mixed> $blocks
     */
    public static function hasOpenResponsesItems(array $blocks): bool
    {
        return array_any($blocks, fn (mixed $block): bool => is_array($block) && static::isOpenResponsesItem($block));
    }

    /**
     * Determine if every one of the given replay blocks is a Responses output item.
     *
     * @param array<array-key, mixed> $blocks
     */
    public static function hasOnlyOpenResponsesItems(array $blocks): bool
    {
        return array_all($blocks, fn (mixed $block): bool => is_array($block) && static::isOpenResponsesItem($block));
    }

    /**
     * Determine if the given replay block is a Responses output item.
     *
     * @param array<string, mixed> $block
     */
    protected static function isOpenResponsesItem(array $block): bool
    {
        $type = (string) ($block['type'] ?? '');

        return isset($block['role'])
            || in_array($type, ['message', 'reasoning', 'function_call', 'function_call_output'], true)
            || str_ends_with($type, '_call')
            || str_contains($type, ':');
    }
}
