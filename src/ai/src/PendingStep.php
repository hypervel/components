<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\Responses\Data\Step;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Tools\ToolNameResolver;
use Hypervel\JsonSchema\Types\Type;

use function array_filter;
use function get_object_vars;
use function in_array;
use function iterator_to_array;

/**
 * A generation step handed to agent middleware before the model is called.
 */
class PendingStep
{
    /**
     * Create a generation step for agent middleware.
     *
     * @param Message[] $messages
     * @param array<ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @param Step[] $steps the steps completed so far in this run
     * @param TextUsage $usage the usage accumulated by the completed steps
     */
    public function __construct(
        public readonly int $number,
        public readonly bool $isFinalStep,
        public readonly string $provider,
        public readonly string $model,
        public readonly ?string $instructions,
        public readonly array $messages,
        public readonly array $tools,
        public readonly ?array $schema,
        public readonly ?TextGenerationOptions $options,
        public readonly array $steps = [],
        public readonly TextUsage $usage = new TextUsage,
        public readonly ?int $timeout = null,
        public readonly ?string $invocationId = null,
    ) {
    }

    /**
     * Determine whether this is the first generation step.
     */
    public function isFirstStep(): bool
    {
        return $this->number === 0;
    }

    /**
     * Create a copy using a different model.
     */
    public function withModel(string $model): self
    {
        return $this->with(['model' => $model]);
    }

    /**
     * Create a copy using different instructions.
     */
    public function withInstructions(?string $instructions): self
    {
        return $this->with(['instructions' => $instructions]);
    }

    /**
     * Replace the history sent for this step only; the run's history still grows from the original.
     *
     * @param iterable<Message> $messages
     */
    public function withMessages(iterable $messages): self
    {
        return $this->with(['messages' => iterator_to_array($messages, false)]);
    }

    /**
     * Create a copy using the given tools.
     *
     * @param iterable<ProviderTool|Tool> $tools
     */
    public function withTools(iterable $tools): self
    {
        return $this->with(['tools' => iterator_to_array($tools, false)]);
    }

    /**
     * Create a copy containing only the named tools.
     */
    public function onlyTools(string ...$names): self
    {
        return $this->withTools(array_filter($this->tools, fn (Tool|ProviderTool $tool): bool => in_array(ToolNameResolver::resolve($tool), $names, true)));
    }

    /**
     * Create a copy excluding the named tools.
     */
    public function withoutTools(string ...$names): self
    {
        return $this->withTools(array_filter($this->tools, fn (Tool|ProviderTool $tool): bool => ! in_array(ToolNameResolver::resolve($tool), $names, true)));
    }

    /**
     * Create a copy using a different tool choice.
     *
     * @param null|array<string, mixed>|string|ToolChoice $toolChoice
     */
    public function withToolChoice(ToolChoice|string|array|null $toolChoice): self
    {
        return $this->withOptions($this->resolvedOptions()->withToolChoice(
            $toolChoice === null ? null : ToolChoice::from($toolChoice),
        ));
    }

    /**
     * Create a copy using a different maximum token count.
     */
    public function withMaxTokens(?int $maxTokens): self
    {
        return $this->withOptions($this->resolvedOptions()->withMaxTokens($maxTokens));
    }

    /**
     * Create a copy using the given provider options.
     *
     * @param array<string, mixed> $providerOptions
     */
    public function withProviderOptions(array $providerOptions): self
    {
        return $this->withOptions($this->resolvedOptions()->withProviderOptions(
            [...($this->options->providerOptions ?? []), ...$providerOptions],
        ));
    }

    /**
     * Create a copy using the given options.
     */
    protected function withOptions(TextGenerationOptions $options): self
    {
        return $this->with(['options' => $options]);
    }

    /**
     * Get the step options, creating an empty set when none were provided.
     */
    protected function resolvedOptions(): TextGenerationOptions
    {
        return $this->options ?? new TextGenerationOptions;
    }

    /**
     * Create a copy with the given property overrides.
     *
     * @param array<string, mixed> $overrides
     */
    protected function with(array $overrides): self
    {
        return new self(...[...get_object_vars($this), ...$overrides]);
    }
}
