<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Closure;
use Generator;
use Hypervel\Ai\Approvals\Decisions;
use Hypervel\Ai\Attributes\Model as ModelAttribute;
use Hypervel\Ai\Attributes\Provider as ProviderAttribute;
use Hypervel\Ai\Attributes\Timeout as TimeoutAttribute;
use Hypervel\Ai\Attributes\UseCheapestModel;
use Hypervel\Ai\Attributes\UseSmartestModel;
use Hypervel\Ai\Attributes\WithoutBroadcasting;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\AgentInput;
use Hypervel\Ai\Contracts\Conversational;
use Hypervel\Ai\Contracts\HasSkills;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Events\AgentFailedOver;
use Hypervel\Ai\Exceptions\FailoverableException;
use Hypervel\Ai\Files\File;
use Hypervel\Ai\Gateway\FakeTextGateway;
use Hypervel\Ai\Gateway\ParentInvocation;
use Hypervel\Ai\Jobs\BroadcastAgent;
use Hypervel\Ai\Jobs\InvokeAgent;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Prompts\AgentPrompt;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\AgentResponse;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\QueuedAgentResponse;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Responses\StreamedAgentResponse;
use Hypervel\Ai\Responses\TextResponse;
use Hypervel\Ai\Support\ConversationSelection;
use Hypervel\Ai\Tools\LoadSkill;
use Hypervel\Ai\Vercel\Vercel;
use Hypervel\Broadcasting\Channel;
use Hypervel\Container\Container;
use Hypervel\Http\UploadedFile;
use Hypervel\Queue\SerializesModels;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;
use WeakReference;

use function array_intersect;
use function array_is_list;
use function array_key_last;
use function array_keys;
use function array_push;
use function array_values;
use function count;
use function is_array;
use function iterator_to_array;
use function method_exists;

/**
 * @phpstan-require-implements Agent
 * @phpstan-import-type AgentToolInput from HasTools
 */
trait Promptable
{
    use SerializesModels;

    /**
     * The ad-hoc message history to send ahead of the next prompt.
     *
     * @var null|list<Message>
     */
    protected ?array $adHocMessages = null;

    /**
     * The runtime tool override, replacing the tools the agent declares.
     */
    protected ?SerializableClosure $runtimeTools = null;

    /**
     * The runtime middleware wrapping the agent's declared middleware.
     *
     * @var array<int, object|string>
     */
    protected array $runtimeMiddleware = [];

    /**
     * Create a new instance of the agent.
     */
    public static function make(mixed ...$arguments): static
    {
        return match (true) {
            $arguments !== [] && ! array_is_list($arguments) => Container::getInstance()->makeWith(static::class, $arguments),
            $arguments !== [] => new static(...$arguments),
            default => Container::getInstance()->make(static::class),
        };
    }

    /**
     * Invoke the agent with a given prompt, or resume a paused run with tool approval decisions.
     */
    public function prompt(
        AgentInput|UserMessage|Decisions|string $prompt,
        array $attachments = [],
        Provider|Lab|array|string|null $provider = null,
        ?string $model = null,
        ?int $timeout = null
    ): AgentResponse {
        [$text, $approvalDecisions, $attachments] = $this->extractPromptInput($prompt, $attachments);

        $messages = $this->flushAdHocMessages();

        $conversationSelection = ConversationSelection::forAgent($this);
        $conversationMessages = $this instanceof Conversational ? iterator_to_array($this->messages(), false) : [];

        $tools = $this->resolveAgentTools();

        $middleware = $this->runtimeMiddleware;

        $invocationId = (string) Str::uuid7();

        $providers = $approvalDecisions !== null
            ? $this->providersForApprovalContinuation($provider, $model)
            : $this->getProvidersAndModelsForFailover($provider, $model);

        [$parentInvocationId, $parentToolInvocationId] = ParentInvocation::current();

        $createPrompt = function (TextProvider $provider, string $model, bool $isFinalAttempt = true) use (
            $text,
            $attachments,
            $timeout,
            $invocationId,
            $approvalDecisions,
            $parentInvocationId,
            $parentToolInvocationId,
            $messages,
            $tools,
            $middleware,
            $conversationSelection,
            $conversationMessages,
        ): AgentPrompt {
            return new AgentPrompt(
                $this,
                $text,
                $attachments,
                $provider,
                $model,
                $this->getTimeout($timeout),
                invocationId: $invocationId,
                approvalDecisions: $approvalDecisions,
                parentInvocationId: $parentInvocationId,
                parentToolInvocationId: $parentToolInvocationId,
                isFinalAttempt: $isFinalAttempt,
                messages: $messages,
                tools: $tools,
                middleware: $middleware,
                conversationSelection: $conversationSelection,
                conversationMessages: $conversationMessages,
            );
        };

        if ($approvalDecisions !== null) {
            [$provider, $model] = $this->resolveProviderAndModel(...$providers[0]);

            return $provider->prompt($createPrompt($provider, $model));
        }

        return $this->withModelFailover($createPrompt, $providers, $invocationId);
    }

    /**
     * Invoke the agent with a given prompt and return a streamable response.
     */
    public function stream(
        AgentInput|UserMessage|Decisions|string $prompt,
        array $attachments = [],
        Provider|Lab|array|string|null $provider = null,
        ?string $model = null,
        ?int $timeout = null
    ): StreamableAgentResponse {
        [$text, $approvalDecisions, $attachments] = $this->extractPromptInput($prompt, $attachments);

        return $this->streamPrompt($text, $approvalDecisions, $attachments, $provider, $model, $timeout);
    }

    /**
     * Stream a text prompt or an approval continuation through the configured providers.
     *
     * @param array<array-key, File|UploadedFile> $attachments
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     */
    private function streamPrompt(
        string $prompt,
        ?Decisions $approvalDecisions,
        array $attachments,
        Provider|Lab|array|string|null $provider,
        ?string $model,
        ?int $timeout
    ): StreamableAgentResponse {
        $contextRunner = Ai::captureContext();

        $providers = $approvalDecisions !== null
            ? $this->providersForApprovalContinuation($provider, $model)
            : $this->getProvidersAndModelsForFailover($provider, $model);
        $resolvedTimeout = $this->getTimeout($timeout);

        $messages = $this->flushAdHocMessages();

        $conversationSelection = ConversationSelection::forAgent($this);
        $conversationMessages = $this instanceof Conversational ? iterator_to_array($this->messages(), false) : [];

        $tools = $this->resolveAgentTools();

        $middleware = $this->runtimeMiddleware;

        $invocationId = (string) Str::uuid7();

        [$parentInvocationId, $parentToolInvocationId] = ParentInvocation::current();

        if (count($providers) === 1) {
            [$resolved, $resolvedModel] = $this->resolveProviderAndModel(...$providers[0]);

            return $resolved->stream(
                new AgentPrompt(
                    $this,
                    $prompt,
                    $attachments,
                    $resolved,
                    $resolvedModel,
                    $resolvedTimeout,
                    invocationId: $invocationId,
                    approvalDecisions: $approvalDecisions,
                    parentInvocationId: $parentInvocationId,
                    parentToolInvocationId: $parentToolInvocationId,
                    messages: $messages,
                    tools: $tools,
                    contextRunner: $contextRunner,
                    middleware: $middleware,
                    conversationSelection: $conversationSelection,
                    conversationMessages: $conversationMessages,
                )
            )->usingContext($contextRunner);
        }

        $meta = new Meta;
        $responseReference = null;

        $outer = new StreamableAgentResponse(
            $invocationId,
            function () use ($providers, $prompt, $approvalDecisions, $attachments, $resolvedTimeout, $invocationId, $parentInvocationId, $parentToolInvocationId, $messages, $tools, $middleware, $contextRunner, $conversationSelection, $conversationMessages, &$responseReference): Generator {
                /** @var WeakReference<StreamableAgentResponse> $responseReference Assigned before iteration. */
                $lastException = null;
                $finalAttempt = array_key_last($providers);

                foreach ($providers as $attempt => [$provider, $model]) {
                    [$provider, $model] = $this->resolveProviderAndModel($provider, $model);
                    $isFinalAttempt = $attempt === $finalAttempt;
                    $innerResponse = null;

                    try {
                        $innerResponse = $provider->stream(
                            new AgentPrompt(
                                $this,
                                $prompt,
                                $attachments,
                                $provider,
                                $model,
                                $resolvedTimeout,
                                invocationId: $invocationId,
                                approvalDecisions: $approvalDecisions,
                                parentInvocationId: $parentInvocationId,
                                parentToolInvocationId: $parentToolInvocationId,
                                isFinalAttempt: $isFinalAttempt,
                                messages: $messages,
                                tools: $tools,
                                contextRunner: $contextRunner,
                                middleware: $middleware,
                                conversationSelection: $conversationSelection,
                                conversationMessages: $conversationMessages,
                            )
                        )->usingContext($contextRunner);

                        // @phpstan-ignore method.nonObject (the response is alive while its stream runs)
                        $innerResponse->then(static fn (StreamedAgentResponse $response): StreamableAgentResponse => $responseReference->get()->adoptStateFrom($response));

                        if ($innerResponse->conversationId !== null) {
                            // @phpstan-ignore method.nonObject (the response is alive while its stream runs)
                            $responseReference->get()->withinConversation($innerResponse->conversationId, $innerResponse->conversationUser);
                        }

                        foreach ($innerResponse as $event) {
                            yield $event;
                        }

                        return;
                    } catch (FailoverableException $e) {
                        if ($innerResponse?->hasYielded()) {
                            throw $e;
                        }

                        $lastException = $isFinalAttempt
                            ? $e
                            : $this->recordAgentFailover($invocationId, $provider, $model, $e);
                    } finally {
                        // The foreach iterator settles the inner turn before this outer cleanup runs.
                        if ($innerResponse !== null && ($outerResponse = $responseReference->get()) !== null) {
                            $outerResponse->withinConversation($innerResponse->conversationId, $innerResponse->conversationUser);
                            $outerResponse->userMessageId = $innerResponse->userMessageId;
                            $outerResponse->assistantMessageId = $innerResponse->assistantMessageId;

                            // The next failover attempt may suspend this generator again.
                            unset($outerResponse);
                        }
                    }
                }

                throw $lastException;
            },
            $meta,
        );

        // Use a weak reference so the producer does not keep its own response alive.
        $responseReference = WeakReference::create($outer);

        return $outer->usingContext($contextRunner);
    }

    /**
     * Invoke the agent in a queued job.
     */
    public function queue(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = [], Provider|Lab|array|string|null $provider = null, ?string $model = null): QueuedAgentResponse
    {
        [$prompt, $attachments] = $this->queueablePrompt($prompt, $attachments);

        if (static::isFaked()) {
            Ai::recordPrompt(
                new QueuedAgentPrompt($this, $prompt, $attachments, $provider, $model),
            );
        }

        return new QueuedAgentResponse(
            InvokeAgent::dispatch($this, $prompt, $attachments, $provider, $model)
        );
    }

    /**
     * Resolve a prompt input into its queueable prompt value and attachments.
     *
     * @param array<array-key, File|UploadedFile> $attachments
     * @return array{Decisions|string, list<File|UploadedFile>}
     */
    private function queueablePrompt(AgentInput|UserMessage|Decisions|string $prompt, array $attachments): array
    {
        [$text, $approvalDecisions, $attachments] = $this->extractPromptInput($prompt, $attachments);

        return [$approvalDecisions ?? $text, $attachments];
    }

    /**
     * Split a prompt input into its text, tool approval decisions, and attachments.
     *
     * @param array<array-key, File|UploadedFile> $attachments
     * @return array{string, ?Decisions, list<File|UploadedFile>}
     */
    private function extractPromptInput(AgentInput|UserMessage|Decisions|string $prompt, array $attachments = []): array
    {
        if ($prompt instanceof AgentInput) {
            $prompt = $prompt->decisions()
                ?? $prompt->message()
                ?? throw new InvalidArgumentException('The agent input contains no user message or approval decisions.');
        }

        $attachments = array_values($attachments);

        return match (true) {
            $prompt instanceof UserMessage => [$prompt->content ?? '', null, [...array_values($prompt->attachments->all()), ...$attachments]],
            $prompt instanceof Decisions => ['', $prompt, $attachments],
            default => [$prompt, null, $attachments],
        };
    }

    /**
     * Invoke the agent with a given prompt and broadcast the streamed events.
     */
    public function broadcast(AgentInput|UserMessage|Decisions|string $prompt, Channel|array $channels, array $attachments = [], bool $now = true, Provider|Lab|array|string|null $provider = null, ?string $model = null): StreamableAgentResponse
    {
        $without = WithoutBroadcasting::eventsFor($this);

        return $this->stream($prompt, $attachments, $provider, $model)
            ->broadcast($channels, $now, $without);
    }

    /**
     * Invoke the agent with a given prompt and broadcast the streamed events immediately.
     */
    public function broadcastNow(AgentInput|UserMessage|Decisions|string $prompt, Channel|array $channels, array $attachments = [], Provider|Lab|array|string|null $provider = null, ?string $model = null): StreamableAgentResponse
    {
        return $this->broadcast($prompt, $channels, $attachments, now: true, provider: $provider, model: $model);
    }

    /**
     * Invoke the agent with a given prompt and broadcast the streamed events.
     */
    public function broadcastOnQueue(AgentInput|UserMessage|Decisions|string $prompt, Channel|array $channels, array $attachments = [], Provider|Lab|array|string|null $provider = null, ?string $model = null): QueuedAgentResponse
    {
        [$prompt, $attachments] = $this->queueablePrompt($prompt, $attachments);

        if (static::isFaked()) {
            Ai::recordPrompt(
                new QueuedAgentPrompt($this, $prompt, $attachments, $provider, $model),
            );
        }

        return new QueuedAgentResponse(
            BroadcastAgent::dispatch($this, $prompt, $channels, $attachments, $provider, $model)
        );
    }

    /**
     * Set the ad-hoc message history to send ahead of the next prompt.
     *
     * @param iterable<int, mixed> $messages
     */
    public function withMessages(iterable $messages): static
    {
        if ($this instanceof Conversational) {
            throw new LogicException('Ad-hoc message history may not be combined with a conversational agent.');
        }

        $history = [];

        foreach ($messages as $message) {
            if (is_array($message) && isset($message['parts'])) {
                array_push($history, ...Vercel::fromUiMessages([$message]));
            } else {
                $history[] = Message::tryFrom($message);
            }
        }

        $this->adHocMessages = $history;

        return $this;
    }

    /**
     * Replace the agent's declared tools for this instance.
     *
     * @param (Closure(list<AgentToolInput>): iterable<array-key, AgentToolInput>)|iterable<array-key, AgentToolInput> $tools
     */
    public function withTools(Closure|iterable $tools): static
    {
        if (! $tools instanceof Closure) {
            $replacements = iterator_to_array($tools, false);

            $tools = fn (): array => $replacements;
        }

        $this->runtimeTools = new SerializableClosure($tools);

        return $this;
    }

    /**
     * Append middleware that wraps the agent's declared middleware for this instance.
     *
     * @param array<int, object|string> $middleware
     */
    public function withMiddleware(array $middleware): static
    {
        foreach ($middleware as $pipe) {
            $this->runtimeMiddleware[] = $pipe instanceof Closure ? new SerializableClosure($pipe) : $pipe;
        }

        return $this;
    }

    /**
     * Resolve the runtime tools for the next invocation, or null when the agent's declared tools apply.
     *
     * @return null|list<AgentToolInput>
     */
    protected function resolveAgentTools(): ?array
    {
        return $this->runtimeTools !== null
            ? iterator_to_array(($this->runtimeTools)($this->declaredTools()), false)
            : null;
    }

    /**
     * Get the tools the agent declares via its own tools method.
     *
     * @return list<AgentToolInput>
     */
    private function declaredTools(): array
    {
        $tools = $this instanceof HasTools ? iterator_to_array($this->tools(), false) : [];

        return $this instanceof HasSkills ? LoadSkill::mergeInto($tools, $this) : $tools;
    }

    /**
     * Get the ad-hoc history for the next prompt and reset it so it cannot leak into a later one.
     *
     * @return null|list<Message>
     */
    private function flushAdHocMessages(): ?array
    {
        return tap($this->adHocMessages, fn (): null => $this->adHocMessages = null);
    }

    /**
     * Invoke prompts created by the given Closure with provider / model failover.
     *
     * @param Closure(TextProvider, string, bool): AgentPrompt $callback
     * @param non-empty-list<array{Provider|string, ?string}> $providers
     */
    private function withModelFailover(Closure $callback, array $providers, string $invocationId): AgentResponse
    {
        $lastException = null;
        $finalAttempt = array_key_last($providers);

        foreach ($providers as $attempt => [$provider, $model]) {
            [$provider, $model] = $this->resolveProviderAndModel($provider, $model);
            $prompt = $callback($provider, $model, $attempt === $finalAttempt);

            try {
                return $provider->prompt($prompt);
            } catch (FailoverableException $e) {
                if (! $prompt->willRetry($e)) {
                    throw $e;
                }

                $lastException = $this->recordAgentFailover($invocationId, $provider, $model, $e);
            }
        }

        throw $lastException;
    }

    /**
     * Get the configured providers and models for failover.
     *
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     * @return non-empty-list<array{Provider|string, ?string}>
     */
    private function getProvidersAndModelsForFailover(Provider|Lab|array|string|null $provider, ?string $model): array
    {
        return Ai::resolveOnDemandProviders($this->getProvidersAndModels($provider, $model));
    }

    /**
     * Get the single provider / model pair an approval continuation must run against, since it may not fail over to a different provider.
     *
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     * @return non-empty-list<array{Provider|string, ?string}>
     */
    private function providersForApprovalContinuation(Provider|Lab|array|string|null $provider, ?string $model): array
    {
        return [$this->getProvidersAndModelsForFailover($provider, $model)[0]];
    }

    /**
     * Resolve the text provider and model for a configured provider / model pair.
     *
     * @return array{TextProvider, string}
     */
    private function resolveProviderAndModel(Provider|string $provider, ?string $model): array
    {
        $provider = Ai::textProviderFor($this, $provider);

        return [$provider, $model ?? $this->getDefaultModelFor($provider)];
    }

    /**
     * Record that an agent failed over to the next configured provider.
     */
    private function recordAgentFailover(string $invocationId, TextProvider $provider, string $model, FailoverableException $exception): FailoverableException
    {
        if (Event::hasListeners(AgentFailedOver::class)) {
            event(new AgentFailedOver($invocationId, $this, $provider, $model, $exception));
        }

        return $exception;
    }

    /**
     * Get the providers and models array for the given initial provider and model values.
     *
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     * @return list<array{Provider|string, ?string}>
     */
    protected function getProvidersAndModels(Provider|Lab|array|string|null $provider, ?string $model): array
    {
        if ($provider === null) {
            if (method_exists($this, 'provider')) {
                $provider = $this->provider();
            } else {
                $attributes = ClassMetadataCache::reflectClass($this)->getAttributes(ProviderAttribute::class);

                $provider = $attributes === [] ? null : $attributes[0]->newInstance()->value;
            }
        }

        if (! is_array($provider) && $model === null) {
            if (method_exists($this, 'model')) {
                $model = $this->model();
            } else {
                $attributes = ClassMetadataCache::reflectClass($this)->getAttributes(ModelAttribute::class);

                $model = $attributes === [] ? null : $attributes[0]->newInstance()->value;
            }
        }

        // @phpstan-ignore hypervel.untypedConfigRead (The default selection accepts provider names, enum cases and failover lists.)
        $resolved = $provider ?? config('ai.default');

        if (is_array($resolved) && array_intersect(array_keys($resolved), ['text', 'image', 'audio', 'transcription', 'embedding', 'reranking', 'classification'])) {
            throw new InvalidArgumentException('The "ai.default" config value must be a string provider name or a Lab enum, not an array.');
        }

        // Laravel's name-keyed map discards provider objects and merges namesakes.
        // Keep ordered pairs so each attempt retains its own credentials.
        return Provider::providerAndModelPairs($resolved, $model);
    }

    /**
     * Get the default model to use for the given provider.
     */
    protected function getDefaultModelFor(TextProvider $provider): string
    {
        $reflection = ClassMetadataCache::reflectClass($this);

        if (! empty($reflection->getAttributes(UseSmartestModel::class))) {
            return $provider->smartestTextModel();
        }

        if (! empty($reflection->getAttributes(UseCheapestModel::class))) {
            return $provider->cheapestTextModel();
        }

        return $provider->defaultTextModel();
    }

    /**
     * Get the timeout to use for the agent prompt.
     */
    protected function getTimeout(?int $timeout): int
    {
        if ($timeout !== null) {
            return $timeout;
        }

        if (method_exists($this, 'timeout')) {
            return $this->timeout();
        }

        $attributes = ClassMetadataCache::reflectClass($this)->getAttributes(TimeoutAttribute::class);

        if ($attributes !== []) {
            return $attributes[0]->newInstance()->value;
        }

        return 60;
    }

    /**
     * Fake the responses returned by the agent.
     *
     * The fake affects subsequent calls for this agent in the worker.
     *
     * @param array<int, null|array<array-key, mixed>|Closure|string|TextResponse|ToolCall>|Closure $responses
     */
    #[TestsOnly]
    public static function fake(Closure|array $responses = []): FakeTextGateway
    {
        return Ai::fakeAgent(static::class, $responses);
    }

    /**
     * Assert that a prompt was received matching a given truth test.
     */
    public static function assertPrompted(Closure|string $callback): void
    {
        Ai::assertAgentWasPrompted(static::class, $callback);
    }

    /**
     * Assert that a certain number of prompts were received.
     */
    public static function assertPromptedTimes(int $times = 1): void
    {
        Ai::assertAgentWasPromptedTimes(static::class, $times);
    }

    /**
     * Assert that a prompt was not received matching a given truth test.
     */
    public static function assertNotPrompted(Closure|string $callback): void
    {
        Ai::assertAgentNotPrompted(static::class, $callback);
    }

    /**
     * Assert that no prompts were received.
     */
    public static function assertNeverPrompted(): void
    {
        Ai::assertAgentNeverPrompted(static::class);
    }

    /**
     * Assert that a queued prompt was received matching a given truth test.
     */
    public static function assertQueued(Closure|string $callback): void
    {
        Ai::assertAgentWasQueued(static::class, $callback);
    }

    /**
     * Assert that a queued prompt was not received matching a given truth test.
     */
    public static function assertNotQueued(Closure|string $callback): void
    {
        Ai::assertAgentNotQueued(static::class, $callback);
    }

    /**
     * Assert that no queued prompts were received.
     */
    public static function assertNeverQueued(): void
    {
        Ai::assertAgentNeverQueued(static::class);
    }

    /**
     * Determine if the agent is currently faked.
     */
    public static function isFaked(): bool
    {
        return Ai::hasFakeGatewayFor(static::class);
    }
}
