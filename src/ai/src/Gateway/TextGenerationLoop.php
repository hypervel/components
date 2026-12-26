<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway;

use Closure;
use Generator;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use Hypervel\Ai\Ai;
use Hypervel\Ai\AiManager;
use Hypervel\Ai\Approvals\Approval;
use Hypervel\Ai\Approvals\Decision;
use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Ai\Attributes\ConcurrentTools;
use Hypervel\Ai\Attributes\RepairToolCalls;
use Hypervel\Ai\Concerns\JoinsReasoning;
use Hypervel\Ai\Contracts\Approvable;
use Hypervel\Ai\Contracts\Gateway\ReplaysFullHistory;
use Hypervel\Ai\Contracts\Gateway\StepTextGateway;
use Hypervel\Ai\Contracts\HasMiddleware;
use Hypervel\Ai\Contracts\Providers\SupportsCodeExecution;
use Hypervel\Ai\Contracts\Providers\SupportsFileSearch;
use Hypervel\Ai\Contracts\Providers\SupportsToolSearch;
use Hypervel\Ai\Contracts\Providers\SupportsWebFetch;
use Hypervel\Ai\Contracts\Providers\SupportsWebSearch;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Contracts\RequiresInput;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Exceptions\ApprovalMismatchException;
use Hypervel\Ai\Exceptions\InvalidToolInputException;
use Hypervel\Ai\Exceptions\NoSuchToolException;
use Hypervel\Ai\Exceptions\ProviderConnectionException;
use Hypervel\Ai\Exceptions\StreamErrorException;
use Hypervel\Ai\Exceptions\ToolExecutionException;
use Hypervel\Ai\Gateway\Concerns\HandlesToolApprovals;
use Hypervel\Ai\Gateway\Concerns\InvokesTools;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\Message;
use Hypervel\Ai\Messages\ToolResultMessage;
use Hypervel\Ai\ObjectSchema;
use Hypervel\Ai\PendingStep;
use Hypervel\Ai\Providers\Tools\CodeExecution;
use Hypervel\Ai\Providers\Tools\FileSearch;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\Providers\Tools\ToolSearch;
use Hypervel\Ai\Providers\Tools\WebFetch;
use Hypervel\Ai\Providers\Tools\WebSearch;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\Step;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Responses\Data\ToolResult;
use Hypervel\Ai\Responses\StructuredTextResponse;
use Hypervel\Ai\Responses\TextResponse;
use Hypervel\Ai\Streaming\Events\Citation;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\ReasoningEnd;
use Hypervel\Ai\Streaming\Events\ReasoningStart;
use Hypervel\Ai\Streaming\Events\StreamEnd;
use Hypervel\Ai\Streaming\Events\StreamEvent;
use Hypervel\Ai\Streaming\Events\StreamStart;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Ai\Streaming\Events\TextEnd;
use Hypervel\Ai\Streaming\Events\TextStart;
use Hypervel\Ai\Streaming\Events\ToolApprovalRequest;
use Hypervel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Hypervel\Ai\Streaming\Events\ToolInputDelta;
use Hypervel\Ai\Streaming\Events\ToolInputError;
use Hypervel\Ai\Streaming\Events\ToolInputStart;
use Hypervel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Hypervel\Ai\Tools\AgentTool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Ai\Tools\Response;
use Hypervel\Ai\Tools\ToolNameResolver;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Validation\Validator as ValidatorContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Coroutine\Exceptions\ChildCancellationException;
use Hypervel\Coroutine\WaitConcurrent;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Engine\Channel;
use Hypervel\JsonSchema\JsonSchema;
use Hypervel\JsonSchema\JsonSchemaTypeFactory;
use Hypervel\JsonSchema\Types\Type;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Log;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;
use LogicException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_reverse;
use function count;
use function hrtime;
use function implode;
use function in_array;
use function intdiv;
use function is_bool;
use function is_string;
use function iterator_to_array;
use function ksort;
use function max;
use function mb_scrub;
use function min;
use function round;
use function strlen;
use function strtolower;
use function time;

class TextGenerationLoop
{
    use HandlesToolApprovals;
    use InvokesTools;
    use JoinsReasoning;

    /**
     * The minimum bytes a sub-agent must add before its unfinished output is reported again.
     */
    private const int PRELIMINARY_OUTPUT_BYTES = 240;

    private const string REPAIR_TOOL_CALLS_CONTEXT_KEY = '__ai.repair_tool_calls';

    private const string TOOL_CONCURRENCY_CONTEXT_KEY = '__ai.tool_concurrency';

    /**
     * The default ceiling for the derived step budget when it is not set explicitly.
     */
    protected const int DEFAULT_MAX_STEPS = 25;

    /**
     * Create a new text generation loop instance.
     */
    public function __construct(protected StepTextGateway $gateway)
    {
    }

    /**
     * Generate a response through model and tool steps.
     *
     * @param list<Message> $messages
     * @param array<ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @param null|array<string, Decision> $approval
     */
    public function generate(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages = [],
        array $tools = [],
        ?array $schema = null,
        ?TextGenerationOptions $options = null,
        ?int $timeout = null,
        ?array $approval = null,
        ?Closure $recordApprovalResults = null,
        ?RunContext $context = null,
    ): TextResponse {
        $this->ensureSingleToolSearch($tools);

        $tools = $this->toolsSupportedBy($provider, $tools);

        $middleware = $this->middlewareFor($options);
        $steps = new Collection;
        $maxSteps = $this->resolveMaxSteps($options, $tools);
        $continuationToken = null;
        $previous = null;
        $accumulatedUsage = new TextUsage;
        $lastResult = null;

        if ($approval !== null) {
            $resumption = $this->resumeFromApproval($approval, $messages, $tools, context: $context);

            $allMessages = $resumption->messages;
            $newMessages = $resumption->newMessages;

            if ($recordApprovalResults !== null) {
                $recordApprovalResults($resumption->results);
            }

            if (! $resumption->shouldContinue) {
                return $this->emptyResponse($provider, $model, $newMessages);
            }
        } else {
            $allMessages = $this->settleAbandonedToolCalls($messages);
            $newMessages = [];
        }

        for ($step = 0; $step < $maxSteps; ++$step) {
            $pending = new PendingStep(
                number: $step,
                isFinalStep: $step + 1 >= $maxSteps,
                provider: $provider->name(),
                model: $model,
                instructions: $instructions,
                messages: $allMessages,
                tools: $tools,
                schema: $schema,
                options: $options?->forStep($step),
                steps: $steps->all(),
                usage: $accumulatedUsage,
                timeout: $timeout,
                invocationId: $context?->invocationId,
            );

            // Held by reference because a short-circuiting middleware returns a result that is not the attempt...
            $attempt = null;

            try {
                $stepResult = $this->runStep($pending, $middleware, function (PendingStep $step) use ($provider, $previous, $context, $allMessages, $continuationToken, &$attempt): StepResult {
                    return $attempt = $this->attempt($step, $previous, $allMessages, $continuationToken, $context, fn (StepContext $stepContext): StepResponse => $this->gateway->generateTextStep(
                        $provider,
                        $step->model,
                        $step->instructions,
                        $step->messages,
                        $step->tools,
                        $step->schema,
                        $step->options,
                        $step->timeout,
                        $stepContext,
                    ));
                });

                if ($stepResult->stopped()) {
                    break;
                }

                /** @var StepResponse $lastResult A buffered step that was not stopped has its response. */
                $lastResult = $stepResult->response();
            } catch (Throwable $exception) {
                // Keep the original exception, including cancellation, as previous if failure reporting throws.
                try {
                    throw $exception;
                } finally {
                    $this->stepFailed($context, $attempt, $exception);
                }
            }

            $prepared = $attempt->step ?? $pending;

            // Recorded before the tools run so a step that dies partway is still kept as far as it got...
            $steps->push($completedStep = $this->buildStep($lastResult));

            $context?->recordStep($completedStep);

            $this->stepCompleted($context, $attempt, $lastResult);

            $accumulatedUsage = $accumulatedUsage->add($lastResult->usage);

            [$toolResults, $pendingApprovals] = $this->stepToolResultsWithOptions($lastResult, $prepared->isFinalStep, $prepared->tools, $prepared->options, $context);

            $completedStep->toolResults = $toolResults;

            $assistantMessage = $this->buildAssistantMessage($lastResult);
            $allMessages[] = $assistantMessage;
            $newMessages[] = $assistantMessage;

            if (filled($toolResults)) {
                $toolResultMessage = new ToolResultMessage(collect($toolResults));
                $allMessages[] = $toolResultMessage;
                $newMessages[] = $toolResultMessage;
            }

            if ($pendingApprovals->isNotEmpty()) {
                return $this->buildFinalResponse($steps, $newMessages, $lastResult)
                    ->withPendingApprovals($pendingApprovals);
            }

            if (blank($toolResults) && $lastResult->finishReason !== FinishReason::Continue) {
                break;
            }

            // Unlike upstream, a response to edited messages is not continued, since the provider stored the edited history the next step must not inherit. A gateway that replays the full history stores none.
            $continuationToken = $this->gateway instanceof ReplaysFullHistory || $prepared->messages === $pending->messages ? $lastResult->continuationToken : null;
            $previous = $prepared;
        }

        return $lastResult === null
            ? $this->emptyResponse($provider, $model, $newMessages)
            : $this->buildFinalResponse($steps, $newMessages, $lastResult);
    }

    /**
     * Stream a response through model and tool steps.
     *
     * @param list<Message> $messages
     * @param array<ProviderTool|Tool> $tools
     * @param null|array<string, Type> $schema
     * @param null|array<string, Decision> $approval
     * @param null|array{Collection<int, ToolCall>, Collection<string, ?Tool>, Collection<string, array<string, mixed>>} $validatedApproval the caller's own eager validateApproval() result, reused instead of re-validating
     */
    public function stream(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages = [],
        array $tools = [],
        ?array $schema = null,
        ?TextGenerationOptions $options = null,
        ?int $timeout = null,
        ?array $approval = null,
        ?Closure $recordApprovalResults = null,
        ?array $validatedApproval = null,
        ?RunContext $context = null,
    ): Generator {
        $this->ensureSingleToolSearch($tools);

        $tools = $this->toolsSupportedBy($provider, $tools);

        $middleware = $this->middlewareFor($options);
        $steps = new Collection;
        $maxSteps = $this->resolveMaxSteps($options, $tools);
        $continuationToken = null;
        $previous = null;
        $accumulatedUsage = new TextUsage;
        $finalReason = null;

        if ($approval !== null) {
            $resumption = $this->resumeFromApproval($approval, $messages, $tools, $validatedApproval, $context);

            $allMessages = $resumption->messages;

            if ($recordApprovalResults !== null) {
                $recordApprovalResults($resumption->results);
            }

            foreach ($resumption->results as $toolResult) {
                yield (new ToolResultEvent(
                    $this->generateEventId(),
                    $toolResult,
                    $toolResult->successful(),
                    $toolResult->error(),
                    time(),
                    denied: $toolResult->denied,
                ))->withInvocationId($invocationId);
            }

            if (! $resumption->shouldContinue) {
                yield (new StreamEnd(
                    $this->generateEventId(),
                    FinishReason::Stop->value,
                    $accumulatedUsage,
                    time(),
                ))->withInvocationId($invocationId);

                return;
            }
        } else {
            $allMessages = $this->settleAbandonedToolCalls($messages);
        }

        for ($step = 0; $step < $maxSteps; ++$step) {
            $pending = new PendingStep(
                number: $step,
                isFinalStep: $step + 1 >= $maxSteps,
                provider: $provider->name(),
                model: $model,
                instructions: $instructions,
                messages: $allMessages,
                tools: $tools,
                schema: $schema,
                options: $options?->forStep($step),
                steps: $steps->all(),
                usage: $accumulatedUsage,
                timeout: $timeout,
                invocationId: $context?->invocationId,
            );

            // Held by reference because a short-circuiting middleware returns a result that is not the attempt...
            $attempt = null;
            $lastError = null;

            try {
                $stepResult = $this->runStep($pending, $middleware, function (PendingStep $step) use ($invocationId, $provider, $previous, $context, $allMessages, $continuationToken, &$attempt): StepResult {
                    return $attempt = $this->attempt($step, $previous, $allMessages, $continuationToken, $context, function (StepContext $stepContext) use ($invocationId, $provider, $step): Generator {
                        try {
                            $stream = $this->gateway->generateStreamStep(
                                $invocationId,
                                $provider,
                                $step->model,
                                $step->instructions,
                                $step->messages,
                                $step->tools,
                                $step->schema,
                                $step->options,
                                $step->timeout,
                                $stepContext,
                            );

                            // Await the first event here so early transfer failures can trigger failover.
                            if (! $stream->valid()) {
                                return $stream->getReturn();
                            }
                        } catch (ResponseTransferException|TimeoutException $exception) {
                            if (Coroutine::causedByCancellation($exception)) {
                                throw $exception;
                            }

                            throw ProviderConnectionException::forProvider($provider->name(), $exception->getCode(), $exception);
                        }

                        return yield from $stream;
                    });
                });

                if ($stepResult->stopped()) {
                    $finalReason = FinishReason::Cancelled;

                    break;
                }

                $reasoningDeltas = [];
                $unfinishedToolInputs = [];

                foreach ($stepResult as $event) {
                    yield $event;

                    if ($event instanceof Error) {
                        $lastError = $event;
                    }

                    if ($event instanceof ReasoningDelta) {
                        $reasoningDeltas[] = $event;
                    }

                    $this->trackUnfinishedToolInput($unfinishedToolInputs, $event);
                }

                $prepared = $attempt->step ?? $pending;
                $result = $stepResult->response();

                if ($result instanceof StepResponse) {
                    foreach ($this->unfinishedToolInputErrors($unfinishedToolInputs, $invocationId) as $error) {
                        yield $error;
                    }
                }

                if (! $stepResult->streamed() && $result instanceof StepResponse) {
                    // Re-yield with distinct keys so iterator_to_array() retains events from every step.
                    foreach ($this->eventsFor($invocationId, $provider, $prepared->model, $result) as $event) {
                        yield $event;
                    }
                } elseif ($result instanceof StepResponse && $reasoningDeltas === [] && filled($result->reasoning)) {
                    foreach ($this->reasoningEvents($invocationId, $result->reasoning) as $event) {
                        yield $event;
                    }
                }

                if ($result instanceof StepResponse && $result->reasoning === '') {
                    $result->reasoning = ReasoningDelta::combine($reasoningDeltas);
                }
            } catch (Throwable $exception) {
                // Keep the original exception, including cancellation, as previous if failure reporting throws.
                try {
                    throw $exception;
                } finally {
                    $this->stepFailed($context, $attempt, $exception);
                }
            }

            // A provider may report an error in the stream itself rather than throwing, which still ends the step. The error event travels on the exception so its type and metadata are not lost...
            if (! $result instanceof StepResponse) {
                $exception = new StreamErrorException($lastError);

                $this->stepFailed($context, $attempt, $exception);

                throw $exception;
            }

            // Recorded before the tools run so a step that dies partway is still kept as far as it got...
            $steps->push($completedStep = $this->buildStep($result));

            $context?->recordStep($completedStep);

            $this->stepCompleted($context, $attempt, $result);

            $accumulatedUsage = $accumulatedUsage->add($result->usage);
            $finalReason = $result->finishReason;

            $toolStream = $this->streamedStepToolResults(
                $result,
                $prepared->isFinalStep,
                $prepared->tools,
                $invocationId,
                $prepared->options,
                $context,
            );

            // Re-yielded rather than delegated so every event keeps a distinct key and iterator_to_array() drops none of them...
            foreach ($toolStream as $event) {
                yield $event;
            }

            [$toolResults, $pendingApprovals] = $toolStream->getReturn();

            $completedStep->toolResults = $toolResults;

            foreach ($toolResults as $toolResult) {
                yield (new ToolResultEvent(
                    $this->generateEventId(),
                    $toolResult,
                    $toolResult->successful(),
                    $toolResult->error(),
                    time(),
                ))->withInvocationId($invocationId);
            }

            $allMessages[] = $this->buildAssistantMessage($result);

            if (filled($toolResults)) {
                $allMessages[] = new ToolResultMessage(collect($toolResults));
            }

            if ($pendingApprovals->isNotEmpty()) {
                yield (new ToolApprovalRequest(
                    $this->generateEventId(),
                    $pendingApprovals,
                    time(),
                    $steps,
                ))->withInvocationId($invocationId);

                break;
            }

            if (blank($toolResults) && $result->finishReason !== FinishReason::Continue) {
                break;
            }

            // Unlike upstream, a response to edited messages is not continued, since the provider stored the edited history the next step must not inherit. A gateway that replays the full history stores none.
            $continuationToken = $this->gateway instanceof ReplaysFullHistory || $prepared->messages === $pending->messages ? $result->continuationToken : null;
            $previous = $prepared;
        }

        // A step that never produced a response has already thrown, so the loop only reaches here having set a reason...
        yield (new StreamEnd(
            $this->generateEventId(),
            ($finalReason ?? FinishReason::Stop)->value,
            $accumulatedUsage,
            time(),
            $steps,
        ))->withInvocationId($invocationId);
    }

    /**
     * Get the runtime and declared middleware wrapping each generation step.
     *
     * @return array<int, object|string>
     */
    protected function middlewareFor(?TextGenerationOptions $options): array
    {
        $declared = $options?->agent instanceof HasMiddleware ? $options->agent->middleware() : [];

        if ($options === null || $options->middleware === []) {
            return $declared;
        }

        // Keep runtime closures wrapped on agents, prompts and options for queued jobs and listeners.
        return [...array_map(
            static fn (object|string $pipe): object|string => $pipe instanceof SerializableClosure ? $pipe->getClosure() : $pipe,
            $options->middleware,
        ), ...$declared];
    }

    /**
     * Each middleware receives a StepResult from $next, whether the inner layer streamed, short-circuited or replaced the step.
     *
     * @param array<int, mixed> $middleware
     * @param Closure(PendingStep): StepResult $run
     */
    protected function runStep(PendingStep $step, array $middleware, Closure $run): StepResult
    {
        $next = $run;

        foreach (array_reverse($middleware) as $pipe) {
            $next = fn (PendingStep $step): StepResult => $this->toStepResult(
                $pipe instanceof Closure ? $pipe($step, $next) : (is_string($pipe) ? resolve($pipe) : $pipe)->handle($step, $next),
            );
        }

        return $next($step);
    }

    /**
     * Normalize a middleware result to a step result.
     */
    protected function toStepResult(mixed $result): StepResult
    {
        return match (true) {
            $result instanceof StepResult => $result,
            $result instanceof StepResponse => new StepResult($result),
            default => throw new LogicException('Agent middleware must return the next step result or a StepResponse.'),
        };
    }

    /**
     * Send the prepared step to the model, reporting its start and any synchronous failure.
     *
     * @param Message[] $history
     * @param Closure(StepContext): (Generator<int, StreamEvent, mixed, null|StepResponse>|StepResponse) $call
     */
    protected function attempt(PendingStep $step, ?PendingStep $previous, array $history, ?string $continuationToken, ?RunContext $context, Closure $call): StepResult
    {
        $stepContext = $this->stepContextFor($step, $previous, $history, $continuationToken);

        $context?->startingStep($stepContext, $step->messages, $step->options, $step->model, $step->instructions, $step->tools);

        $startedAt = hrtime(true);

        try {
            $source = $call($stepContext);
        } catch (Throwable $exception) {
            // Keep the original exception, including cancellation, as previous if failure reporting throws.
            try {
                throw $exception;
            } finally {
                $context?->stepFailed($stepContext, $exception, $this->elapsedMilliseconds($startedAt), $step->model);
            }
        }

        return new StepResult($source, $step, $stepContext, $startedAt);
    }

    /**
     * A step that middleware answered itself was never attempted and reports nothing.
     */
    protected function stepCompleted(?RunContext $context, ?StepResult $attempt, StepResponse $response): void
    {
        if ($attempt !== null) {
            // @phpstan-ignore property.nonObject (an attempt records its step and start time), argument.type (an attempt records its step and start time)
            $context?->stepCompleted($attempt->context, $response, $this->elapsedMilliseconds($attempt->startedAt), $attempt->step->model);
        }
    }

    /**
     * Report a failed generation attempt when one was made.
     */
    protected function stepFailed(?RunContext $context, ?StepResult $attempt, Throwable $exception): void
    {
        if ($attempt !== null) {
            // @phpstan-ignore property.nonObject (an attempt records its step and start time), argument.type (an attempt records its step and start time)
            $context?->stepFailed($attempt->context, $exception, $this->elapsedMilliseconds($attempt->startedAt), $attempt->step->model);
        }
    }

    /**
     * A continuation replays only unchanged history, model and instructions.
     *
     * @param Message[] $history
     */
    protected function stepContextFor(PendingStep $step, ?PendingStep $previous, array $history, ?string $continuationToken): StepContext
    {
        // Unlike upstream, the token of a gateway that sends the full history every step, such as Anthropic's execution container, outlives changes to the step.
        $reusable = $this->gateway instanceof ReplaysFullHistory
            || ($step->messages === $history && $step->model === $previous?->model && $step->instructions === $previous->instructions);

        return new StepContext(
            stepNumber: $step->number,
            isFinalStep: $step->isFinalStep,
            continuationToken: $reusable ? $continuationToken : null,
        );
    }

    /**
     * The stream events describing a step response that was produced without streaming.
     *
     * @return Generator<int, StreamEvent>
     */
    protected function eventsFor(string $invocationId, TextProvider $provider, string $model, StepResponse $response): Generator
    {
        yield (new StreamStart($this->generateEventId(), $provider->name(), $model, time()))->withInvocationId($invocationId);

        if (filled($response->reasoning)) {
            foreach ($this->reasoningEvents($invocationId, $response->reasoning) as $event) {
                yield $event;
            }
        }

        $messageId = $this->generateEventId();

        if (filled($response->text)) {
            yield (new TextStart($this->generateEventId(), $messageId, time()))->withInvocationId($invocationId);
            yield (new TextDelta($this->generateEventId(), $messageId, $response->text, time()))->withInvocationId($invocationId);
            yield (new TextEnd($this->generateEventId(), $messageId, time()))->withInvocationId($invocationId);
        }

        foreach ($response->meta->citations as $citation) {
            yield (new Citation($this->generateEventId(), $messageId, $citation, time()))->withInvocationId($invocationId);
        }

        foreach ($response->toolCalls as $toolCall) {
            yield (new ToolCallEvent($this->generateEventId(), $toolCall, time()))->withInvocationId($invocationId);
        }
    }

    /**
     * Emit reasoning supplied as a completed block.
     *
     * @return Generator<int, StreamEvent>
     */
    private function reasoningEvents(string $invocationId, string $reasoning): Generator
    {
        $reasoningId = $this->generateEventId();

        yield (new ReasoningStart($this->generateEventId(), $reasoningId, time()))->withInvocationId($invocationId);
        yield (new ReasoningDelta($this->generateEventId(), $reasoningId, $reasoning, time()))->withInvocationId($invocationId);
        yield (new ReasoningEnd($this->generateEventId(), $reasoningId, time()))->withInvocationId($invocationId);
    }

    /**
     * Resolve the step budget: explicit `maxSteps`, else 1.5x tools capped at the ceiling, else 5.
     *
     * @param array<ProviderTool|Tool> $tools
     */
    protected function resolveMaxSteps(?TextGenerationOptions $options, array $tools): int
    {
        if ($options?->maxSteps !== null) {
            return max(1, $options->maxSteps);
        }

        $count = ToolSearch::budget($tools);
        $maxSteps = $count > 0 ? min((int) round($count * 1.5), self::DEFAULT_MAX_STEPS) : 5;

        return $maxSteps + (int) RepairToolCalls::isAppliedTo($options?->agent);
    }

    /**
     * Resolve tool results using the generation options for the current step.
     *
     * @param array<ProviderTool|Tool> $tools
     * @return array{array<int, ToolResult>, Collection<int, PendingApproval>}
     */
    private function stepToolResultsWithOptions(StepResponse $result, bool $isFinalStep, array $tools, ?TextGenerationOptions $options, ?RunContext $context = null): array
    {
        // Carry the option without changing or bypassing the protected tool-result extension signatures.
        $previous = CoroutineContext::get(self::TOOL_CONCURRENCY_CONTEXT_KEY);
        CoroutineContext::set(self::TOOL_CONCURRENCY_CONTEXT_KEY, $this->toolConcurrency($options));

        try {
            return $this->withRepairSetting(
                $options,
                fn (): array => $this->stepToolResults($result, $isFinalStep, $tools, $context),
            );
        } finally {
            if ($previous === null) {
                CoroutineContext::forget(self::TOOL_CONCURRENCY_CONTEXT_KEY);
            } else {
                CoroutineContext::set(self::TOOL_CONCURRENCY_CONTEXT_KEY, $previous);
            }
        }
    }

    /**
     * Get the agent's opted-in tool concurrency, retaining serial execution by default.
     */
    private function toolConcurrency(?TextGenerationOptions $options): int
    {
        if ($options?->agent === null) {
            return 1;
        }

        $attributes = ClassMetadataCache::reflectClass($options->agent)->getAttributes(ConcurrentTools::class);

        return $attributes === [] ? 1 : $attributes[0]->newInstance()->max;
    }

    /**
     * Run the given callback with the tool call repair setting the step's agent asks for.
     */
    private function withRepairSetting(?TextGenerationOptions $options, Closure $callback): mixed
    {
        $repairsToolCalls = CoroutineContext::get(self::REPAIR_TOOL_CALLS_CONTEXT_KEY);

        CoroutineContext::set(self::REPAIR_TOOL_CALLS_CONTEXT_KEY, RepairToolCalls::isAppliedTo($options?->agent));

        try {
            return $callback();
        } finally {
            if ($repairsToolCalls === null) {
                CoroutineContext::forget(self::REPAIR_TOOL_CALLS_CONTEXT_KEY);
            } else {
                CoroutineContext::set(self::REPAIR_TOOL_CALLS_CONTEXT_KEY, $repairsToolCalls);
            }
        }
    }

    /**
     * Tool results to continue the loop with, plus any pending approvals that pause it.
     *
     * @param array<ProviderTool|Tool> $tools
     * @return array{array<int, ToolResult>, Collection<int, PendingApproval>}
     */
    protected function stepToolResults(StepResponse $result, bool $isFinalStep, array $tools, ?RunContext $context = null): array
    {
        return $this->earlyStepToolResults($result)
            ?? $this->approvalAwareToolResults($result->toolCalls, $tools, $isFinalStep, $context);
    }

    /**
     * The early outcome for steps that pause or execute nothing, or null when tools should run.
     *
     * @return null|array{array<int, ToolResult>, Collection<int, PendingApproval>}
     */
    protected function earlyStepToolResults(StepResponse $result): ?array
    {
        if (filled($result->pendingApprovals)) {
            return [[], collect($result->pendingApprovals)];
        }

        if ($result->finishReason !== FinishReason::ToolCalls || blank($result->toolCalls)) {
            return [[], collect()];
        }

        return null;
    }

    /**
     * Get tool results while streaming sub-agent activity.
     *
     * @param array<ProviderTool|Tool> $tools
     * @return Generator<int, ToolResultEvent, mixed, array{array<int, ToolResult>, Collection<int, PendingApproval>}>
     */
    protected function streamedStepToolResults(StepResponse $result, bool $isFinalStep, array $tools, string $invocationId, ?TextGenerationOptions $options = null, ?RunContext $context = null): Generator
    {
        if (($earlyOutcome = $this->earlyStepToolResults($result)) !== null) {
            return $earlyOutcome;
        }

        [$resolved, $pendingApprovals] = $this->withRepairSetting(
            $options,
            fn (): array => $this->resolveToolCalls($result->toolCalls, $tools, $isFinalStep),
        );

        if (count($resolved) > 1 && ($max = $this->toolConcurrency($options)) > 1 && ! $isFinalStep) {
            $results = yield from $this->concurrentToolResults($resolved, $max, function (ToolCall $toolCall, ?Tool $tool) use ($options, $tools, $invocationId, $context): Generator {
                if (! $tool instanceof AgentTool) {
                    return $this->withRepairSetting(
                        $options,
                        fn (): ToolResult => $this->resolvedToolResult($toolCall, $tool, false, $tools, $context),
                    );
                }

                return yield from $this->streamedAgentToolResult($tool, $toolCall, $invocationId, $context);
            }, $context);

            return [$results, $pendingApprovals];
        }

        $toolResults = [];

        foreach ($resolved as [$toolCall, $tool]) {
            if (! $tool instanceof AgentTool || $isFinalStep) {
                $toolResults[] = $this->withRepairSetting(
                    $options,
                    fn (): ToolResult => $this->resolvedToolResult($toolCall, $tool, $isFinalStep, $tools, $context),
                );

                continue;
            }

            $toolResults[] = yield from $this->streamedAgentToolResult($tool, $toolCall, $invocationId, $context);
        }

        return [$toolResults, $pendingApprovals];
    }

    /**
     * Track the input of each tool call the step has started streaming but not yet called.
     *
     * @param array<array-key, array{name: string, input: string}> $toolInputs
     */
    protected function trackUnfinishedToolInput(array &$toolInputs, StreamEvent $event): void
    {
        // Updated in place: returning a modified copy would re-copy the accumulated input on every delta.
        if ($event instanceof ToolInputStart) {
            $toolInputs[$event->toolId] = ['name' => $event->toolName, 'input' => ''];
        } elseif ($event instanceof ToolInputDelta && isset($toolInputs[$event->toolId])) {
            $toolInputs[$event->toolId]['input'] .= $event->delta;
        } elseif ($event instanceof ToolCallEvent) {
            unset($toolInputs[$event->toolCall->id]);
        }
    }

    /**
     * Get the errors for the tool calls whose input started streaming but that the step never called, such as one cut off by the token limit.
     *
     * @param array<array-key, array{name: string, input: string}> $toolInputs
     * @return Generator<int, ToolInputError>
     */
    protected function unfinishedToolInputErrors(array $toolInputs, string $invocationId): Generator
    {
        foreach ($toolInputs as $id => $toolInput) {
            yield (new ToolInputError(
                $this->generateEventId(),
                (string) $id,
                $toolInput['name'],
                $toolInput['input'],
                'This tool call was not executed because its input did not complete.',
                time(),
            ))->withInvocationId($invocationId);
        }
    }

    /**
     * Stream a sub-agent's output as preliminary results, then record its final or failed result.
     *
     * @return Generator<int, ToolResultEvent, mixed, ToolResult>
     */
    private function streamedAgentToolResult(AgentTool $tool, ToolCall $toolCall, string $invocationId, ?RunContext $context): Generator
    {
        $events = $this->executeAgentToolStreaming($tool, $toolCall->arguments, $toolCall->id, $context);

        try {
            yield from $this->preliminaryToolResults($events, $toolCall, $invocationId);

            return $this->recordedToolResult($this->toolResult($toolCall, $events->getReturn()), $context);
        } catch (ToolExecutionException $exception) {
            return $this->recordedToolResult($this->failedToolResult($toolCall, $exception), $context);
        }
    }

    /**
     * Report the output a still running tool has produced so far.
     *
     * @param Generator<int, StreamEvent, mixed, string> $events
     * @return Generator<int, ToolResultEvent>
     */
    protected function preliminaryToolResults(Generator $events, ToolCall $toolCall, string $invocationId): Generator
    {
        $deltas = [];
        $written = 0;
        $reportedAt = 0;

        foreach ($events as $event) {
            // Step starts and the sub-agent's tool results let combine() separate steps as the final result does...
            if ($event instanceof StreamStart || $event instanceof ToolResultEvent) {
                $deltas[] = $event;

                continue;
            }

            if (! $event instanceof TextDelta) {
                continue;
            }

            $deltas[] = $event;
            $written += strlen($event->delta);

            // Full snapshots need a growing interval to keep retained and transmitted text linear.
            if ($written - $reportedAt < max(self::PRELIMINARY_OUTPUT_BYTES, intdiv($reportedAt, 4))) {
                continue;
            }

            $reportedAt = $written;

            $result = $this->toolResult($toolCall, TextDelta::combine($deltas));

            yield (new ToolResultEvent(
                $this->generateEventId(),
                $result,
                $result->successful(),
                $result->error(),
                time(),
                preliminary: true,
            ))->withInvocationId($invocationId);
        }
    }

    /**
     * Execute a sub-agent tool, streaming its activity while reporting through the run context.
     *
     * @param array<array-key, mixed> $arguments
     * @return Generator<int, StreamEvent, mixed, string>
     */
    protected function executeAgentToolStreaming(AgentTool $tool, array $arguments, ?string $toolCallId = null, ?RunContext $context = null): Generator
    {
        $toolInvocationId = (string) Str::uuid7();
        $parentInvocationId = $context?->invocationId;

        $context?->invokingTool($tool, $arguments, $toolInvocationId);

        $startedAt = hrtime(true);

        // Only the sub-agent itself may fail the tool call, so a listener that throws is never reported as a tool failure...
        try {
            $events = $tool->stream(new Request($arguments, $toolCallId, $toolInvocationId));

            // Advanced by hand so every resumption of the child run, not only the first, sees this tool call as its parent...
            while (ParentInvocation::within($parentInvocationId, $toolInvocationId, fn (): bool => $events->valid())) {
                yield $events->current();

                ParentInvocation::within($parentInvocationId, $toolInvocationId, function () use ($events): void {
                    $events->next();
                });
            }

            $result = (string) $events->getReturn();
        } catch (Throwable $exception) {
            // Keep the original exception, including cancellation, as previous if failure reporting throws.
            try {
                // Unlike upstream, cancellation is not wrapped, so the caller never recovers it as the tool's own failure.
                throw Coroutine::causedByCancellation($exception) ? $exception : new ToolExecutionException($exception);
            } finally {
                $context?->toolFailed($tool, $arguments, $exception, $toolInvocationId, $this->elapsedMilliseconds($startedAt));
            }
        }

        $context?->toolInvoked($tool, $arguments, $result, $toolInvocationId, $this->elapsedMilliseconds($startedAt));

        return $result;
    }

    /**
     * Run the executable tools and collect any pending approvals.
     *
     * @param ToolCall[] $toolCalls
     * @param array<ProviderTool|Tool> $tools
     * @return array{array<int, ToolResult>, Collection<int, PendingApproval>}
     */
    protected function approvalAwareToolResults(array $toolCalls, array $tools, bool $isFinalStep = false, ?RunContext $context = null): array
    {
        [$resolved, $pendingApprovals] = $this->resolveToolCalls($toolCalls, $tools, $isFinalStep);

        if (count($resolved) > 1 && ($max = CoroutineContext::get(self::TOOL_CONCURRENCY_CONTEXT_KEY, 1)) > 1 && ! $isFinalStep) {
            $execution = $this->concurrentToolResults(
                $resolved,
                $max,
                fn (ToolCall $toolCall, ?Tool $tool): ToolResult => $this->resolvedToolResult($toolCall, $tool, false, $tools, $context),
                $context,
            );

            iterator_to_array($execution, false);

            return [$execution->getReturn(), $pendingApprovals];
        }

        $toolResults = array_map(
            fn (array $pair): ToolResult => $this->resolvedToolResult($pair[0], $pair[1], $isFinalStep, $tools, $context),
            $resolved,
        );

        return [$toolResults, $pendingApprovals];
    }

    /**
     * Execute a bounded group of tools, forwarding live events and retaining result order.
     *
     * @param array<int, array{ToolCall, ?Tool}> $resolved
     * @param Closure(ToolCall, ?Tool): (Generator<int, ToolResultEvent, mixed, ToolResult>|ToolResult) $execute
     * @return Generator<int, ToolResultEvent, mixed, array<int, ToolResult>>
     */
    private function concurrentToolResults(array $resolved, int $max, Closure $execute, ?RunContext $context): Generator
    {
        $runner = $context?->contextRunner() ?? Ai::captureContext();
        DB::releaseIdleConnections();

        $count = count($resolved);
        $concurrent = new WaitConcurrent($max = min($max, $count));
        /** @var Channel<ToolResultEvent> $events */
        $events = new Channel($max);
        $next = 0;
        $completed = 0;
        $results = [];
        $failure = null;

        try {
            for ($worker = 0; $worker < $max && $next < $count && $failure === null; ++$worker) {
                $concurrent->fork(function () use ($resolved, $execute, $runner, $count, $events, &$next, &$completed, &$results, &$failure): void {
                    $work = function () use ($resolved, $execute, $count, $events, &$next, &$completed, &$results, &$failure): void {
                        while ($next < $count && $failure === null && ! $events->isClosed()) {
                            // Reserve before invoking user code, which may suspend immediately.
                            $index = $next++;
                            $result = $execute(...$resolved[$index]);

                            if ($result instanceof Generator) {
                                foreach ($result as $event) {
                                    if (! $events->push($event)) {
                                        if ($events->wasCanceled()) {
                                            throw new CanceledException('Forwarding tool output was canceled.');
                                        }

                                        return;
                                    }
                                }

                                $result = $result->getReturn();
                            }

                            $results[$index] = $result;

                            if (++$completed === $count) {
                                $events->close();
                            }
                        }
                    };

                    try {
                        $runner === null ? $work() : $runner($work);
                    } catch (Throwable $exception) {
                        $failure ??= Coroutine::causedByCancellation($exception)
                            ? new ChildCancellationException('An AI tool was canceled while its owner remained active.', previous: $exception)
                            : $exception;
                        $events->close();
                    }
                }, [self::REPAIR_TOOL_CALLS_CONTEXT_KEY, ParentInvocation::PARENT_INVOCATION_CONTEXT_KEY, AiManager::ON_DEMAND_PROVIDERS_CONTEXT_KEY, ContextRepository::CONTEXT_KEY, ConnectionResolver::DEFAULT_CONNECTION_CONTEXT_KEY]);
            }

            while ($failure === null) {
                $event = $events->pop();

                if ($event === false) {
                    if ($events->wasCanceled()) {
                        throw new CanceledException('Waiting for tool output was canceled.');
                    }

                    break;
                }

                yield $event;
            }

            if ($failure !== null) {
                throw $failure;
            }
        } finally {
            $events->close();
            $concurrent->cancel();
            $concurrent->wait();
        }

        ksort($results);

        return $results;
    }

    /**
     * Execute the resolved tool call, or mark it as repaired or exhausted when it can no longer run.
     *
     * @param array<ProviderTool|Tool> $tools
     */
    protected function resolvedToolResult(ToolCall $toolCall, ?Tool $tool, bool $isFinalStep, array $tools = [], ?RunContext $context = null): ToolResult
    {
        return $this->recordedToolResult(match (true) {
            ! $tool instanceof Tool && CoroutineContext::get(self::REPAIR_TOOL_CALLS_CONTEXT_KEY, false) => $this->toolResult($toolCall, "Tool '{$toolCall->name}' does not exist. Available tools: {$this->availableToolNames($tools)}.", failed: true),
            $isFinalStep => $this->toolResult($toolCall, 'The agent reached its maximum number of steps without running this tool call.', failed: true),
            // @phpstan-ignore argument.type (`resolveToolCalls()` throws for a missing tool unless one of the arms above handles it)
            default => $this->executedToolResult($toolCall, $tool, $context),
        }, $context);
    }

    /**
     * Execute the tool for the given call, returning a failure to the model instead of ending the run.
     */
    protected function executedToolResult(ToolCall $toolCall, Tool $tool, ?RunContext $context = null): ToolResult
    {
        try {
            $response = $this->invokeTool($tool, $toolCall->arguments, $toolCall->id, $context);
        } catch (ToolExecutionException $exception) {
            return $this->failedToolResult($toolCall, $exception);
        }

        return $this->toolResult($toolCall, (string) $response, data: $response->data);
    }

    /**
     * Report the given tool failure and turn it into a result the model can react to.
     */
    protected function failedToolResult(ToolCall $toolCall, ToolExecutionException $exception): ToolResult
    {
        report($exception->exception);

        return $this->toolResult($toolCall, $this->failedToolResultText($exception->exception), failed: true);
    }

    /**
     * Get the result the model receives for a tool that threw.
     */
    protected function failedToolResultText(Throwable $exception): string
    {
        // Unlike upstream, the exception message is only included in debug mode. It can carry query bindings,
        // server paths and other details that should not reach the provider, the conversation or the client...
        return config()->boolean('app.debug')
            ? 'The tool call failed: ' . mb_scrub($exception->getMessage(), 'UTF-8')
            : 'The tool call failed.';
    }

    /**
     * Answer the recorded step with the result its tool just produced.
     */
    protected function recordedToolResult(ToolResult $result, ?RunContext $context): ToolResult
    {
        $context?->recordToolResult($result);

        return $result;
    }

    /**
     * Create a tool result for the given tool call.
     *
     * @param null|array<string, mixed> $data
     */
    protected function toolResult(ToolCall $toolCall, mixed $result, bool $failed = false, ?array $data = null): ToolResult
    {
        return new ToolResult(
            $toolCall->id,
            $toolCall->name,
            $toolCall->arguments,
            $result,
            $toolCall->resultId,
            failed: $failed,
            data: $data,
        );
    }

    /**
     * Split the step's tool calls into executable [ToolCall, Tool] pairs and pending approvals.
     *
     * @param ToolCall[] $toolCalls
     * @param array<ProviderTool|Tool> $tools
     * @return array{array<int, array{ToolCall, ?Tool}>, Collection<int, PendingApproval>}
     */
    protected function resolveToolCalls(array $toolCalls, array $tools, bool $isFinalStep): array
    {
        $pendingApprovals = collect();
        $resolved = [];

        foreach ($toolCalls as $toolCall) {
            $tool = $this->findTool($toolCall->name, $tools);
            $toolCall = $this->withModelArguments($toolCall, $tool);

            $approval = $tool instanceof Tool ? $this->approvalForTool($tool, $toolCall) : null;

            if ($approval instanceof Approval) {
                $pendingApprovals->push($this->pendingApproval($toolCall, $approval));

                continue;
            }

            if (! $tool instanceof Tool && ! $isFinalStep && ! CoroutineContext::get(self::REPAIR_TOOL_CALLS_CONTEXT_KEY, false)) {
                throw new NoSuchToolException($toolCall->name);
            }

            $resolved[] = [$toolCall, $tool];
        }

        return [$resolved, $pendingApprovals];
    }

    /**
     * The names of the locally executable tools, as advertised back to a model that called an unknown one.
     *
     * @param array<ProviderTool|Tool> $tools
     */
    protected function availableToolNames(array $tools): string
    {
        return implode(', ', array_map(
            ToolNameResolver::resolve(...),
            array_filter($tools, fn (mixed $tool): bool => $tool instanceof Tool),
        )) ?: 'none';
    }

    /**
     * Apply the approval's decisions to the pending pause, returning the updated history and resume state.
     *
     * @param array<string, Decision> $approval
     * @param Message[] $messages
     * @param array<ProviderTool|Tool> $tools
     * @param null|array{Collection<int, ToolCall>, Collection<string, ?Tool>, Collection<string, array<string, mixed>>} $validatedApproval a caller's own eager validateApproval() result, reused instead of re-validating
     */
    protected function resumeFromApproval(array $approval, array $messages, array $tools, ?array $validatedApproval = null, ?RunContext $context = null): ApprovalResumption
    {
        $messages = $this->settleAbandonedToolCalls($messages, exceptLatestAssistantTurn: true);

        [$approvalResults, $shouldContinue] = $this->resolveApprovalResults($approval, $messages, $tools, $validatedApproval, $context);

        $newMessages = [];

        if (filled($approvalResults)) {
            [$messages, $newMessages] = $this->appendApprovalResults($messages, $approvalResults);
        }

        return new ApprovalResumption(
            messages: $messages,
            newMessages: $newMessages,
            results: $approvalResults,
            shouldContinue: $shouldContinue,
        );
    }

    /**
     * Claim the pending calls and record each decision's outcome before executing the next.
     *
     * @param array<string, Decision> $approval
     * @param Message[] $messages
     * @param array<ProviderTool|Tool> $tools
     * @param null|array{Collection<int, ToolCall>, Collection<string, ?Tool>, Collection<string, array<string, mixed>>} $validatedApproval a caller's own eager validateApproval() result, reused instead of re-validating
     * @return array{array<int, ToolResult>, bool}
     */
    protected function resolveApprovalResults(array $approval, array $messages, array $tools, ?array $validatedApproval = null, ?RunContext $context = null): array
    {
        [$pendingToolCalls, $resolvedTools, $validatedArguments] = $validatedApproval ?? $this->validateApproval($approval, $messages, $tools);

        $context?->claimPendingApprovals(array_column($pendingToolCalls->all(), 'id'));

        $toolResults = [];
        $hasBareRejection = false;

        foreach ($pendingToolCalls as $toolCall) {
            $tool = $resolvedTools[$toolCall->id];

            $decision = $tool instanceof Tool && ! $tool instanceof Approvable && ! $tool instanceof RequiresInput
                ? Decision::reject('This tool call was not executed because it was not pending approval.')
                : $approval[$toolCall->id] ?? $approval['*'] ?? Decision::reject('The user rejected this tool call.');

            if ($decision->isRejected()) {
                $hasBareRejection = $hasBareRejection || $decision->result === null;

                $toolResults[] = $result = new ToolResult(
                    $toolCall->id,
                    $toolCall->name,
                    $toolCall->arguments,
                    $decision->result ?? 'The user rejected this tool call.',
                    $toolCall->resultId,
                    denied: true,
                );

                $context?->recordApprovalResult($result);

                continue;
            }

            if (! $tool instanceof Tool) {
                throw new NoSuchToolException($toolCall->name);
            }

            $arguments = $validatedArguments[$toolCall->id] ?? $this->argumentsForDecision($decision, $toolCall);
            $failed = false;

            // Unlike upstream, only the tool's own failure is reported and returned to the model, as in executedToolResult().
            // A listener exception or cancellation ends the run, so a tool that ran is never presented to the model as failed...
            try {
                $response = $this->invokeTool($tool, $arguments, $toolCall->id, $context);
            } catch (ToolExecutionException $exception) {
                report($exception->exception);

                $failed = true;
                $response = new Response($this->failedToolResultText($exception->exception));
            }

            $toolResults[] = $result = new ToolResult(
                $toolCall->id,
                $toolCall->name,
                $arguments,
                (string) $response,
                $toolCall->resultId,
                failed: $failed,
                data: $response->data,
            );

            $context?->recordApprovalResult($result);
        }

        return [$toolResults, ! $hasBareRejection];
    }

    /**
     * Resolve the arguments a decision executes the tool with.
     *
     * @return array<string, mixed>
     */
    protected function argumentsForDecision(Decision $decision, ToolCall $toolCall, ?Approval $approval = null): array
    {
        if (! $decision->isSubmitted()) {
            return $decision->arguments ?? $toolCall->arguments;
        }

        $properties = $approval?->inputSchema['properties'] ?? [];

        return [...$toolCall->arguments, ...array_intersect_key($decision->arguments ?? [], $properties)];
    }

    /**
     * Get the tool call without any value the model set for a key only the caller may supply.
     */
    protected function withModelArguments(ToolCall $toolCall, ?Tool $tool): ToolCall
    {
        if (! $tool instanceof RequiresInput) {
            return $toolCall;
        }

        $callerOnly = array_diff_key(
            $tool->input(new JsonSchemaTypeFactory, new Request($toolCall->arguments, $toolCall->id)),
            $tool->schema(new JsonSchemaTypeFactory),
        );

        $modelCall = clone $toolCall;
        $modelCall->arguments = array_diff_key($toolCall->arguments, $callerOnly);

        return $modelCall;
    }

    /**
     * Determine whether the history ends in a pause a real run could have left: every pending call is for a tool the agent still has, and at least one of them asks for approval.
     *
     * @param Message[] $messages
     * @param array<ProviderTool|Tool> $tools
     */
    public function pausedForApproval(array $messages, array $tools): bool
    {
        [$pendingToolCalls] = $this->pendingToolCalls($messages);

        $pendingTools = $this->toolsForPendingCalls($pendingToolCalls, $tools);

        return ! $pendingTools->containsStrict(null)
            && $pendingToolCalls->contains(fn (ToolCall $toolCall): bool => $this->approvalForTool(
                $pendingTools[$toolCall->id],
                $this->withModelArguments($toolCall, $pendingTools[$toolCall->id]),
            ) instanceof Approval);
    }

    /**
     * Read a submission carrying a boolean "approved" to a pause that waits only on approval as that approval, the way AG-UI clients resolve an approval interrupt.
     *
     * @param array<string, Decision> $approval
     * @param Message[] $messages
     * @param array<ProviderTool|Tool> $tools
     * @return array<string, Decision>
     */
    public function approvalDecisionsFor(array $approval, array $messages, array $tools): array
    {
        $submitted = [];

        foreach ($approval as $toolCallId => $decision) {
            $approved = $decision->arguments['approved'] ?? null;

            if ($decision->isSubmitted() && is_bool($approved)) {
                $submitted[$toolCallId] = $approved;
            }
        }

        if ($submitted === []) {
            return $approval;
        }

        [$pendingToolCalls] = $this->pendingToolCalls($messages);

        $pendingTools = $this->toolsForPendingCalls($pendingToolCalls, $tools);

        foreach ($pendingToolCalls as $toolCall) {
            if (! isset($submitted[$toolCall->id])) {
                continue;
            }

            $tool = $pendingTools[$toolCall->id];

            if ($this->approvalForTool($tool, $this->withModelArguments($toolCall, $tool))?->inputSchema === null) {
                $approval[$toolCall->id] = $submitted[$toolCall->id] ? Decision::approve() : Decision::reject();
            }
        }

        return $approval;
    }

    /**
     * Find the tool each pending call is for, keyed by the call's id.
     *
     * @param Collection<int, ToolCall> $pendingToolCalls
     * @param array<ProviderTool|Tool> $tools
     * @return Collection<string, ?Tool>
     */
    protected function toolsForPendingCalls(Collection $pendingToolCalls, array $tools): Collection
    {
        return $pendingToolCalls->mapWithKeys(fn (ToolCall $toolCall): array => [
            $toolCall->id => $this->findTool($toolCall->name, $tools),
        ]);
    }

    /**
     * Validate the approval's decisions against the pending tool calls, throwing on any mismatch.
     *
     * @param array<string, Decision> $approval
     * @param Message[] $messages
     * @param array<ProviderTool|Tool> $tools
     * @return array{Collection<int, ToolCall>, Collection<string, ?Tool>, Collection<string, array<string, mixed>>}
     */
    public function validateApproval(array $approval, array $messages, array $tools): array
    {
        [$pendingToolCalls, $resolvedToolCallIds] = $this->pendingToolCalls($messages);

        $pendingIds = $pendingToolCalls->pluck('id');

        $decisionIds = collect(array_keys($approval))->reject(
            fn (int|string $id): bool => $id === '*',
        );

        $resolvedTools = $this->toolsForPendingCalls($pendingToolCalls, $tools);

        $pendingToolCalls = $pendingToolCalls->map(
            fn (ToolCall $toolCall): ToolCall => $this->withModelArguments($toolCall, $resolvedTools[$toolCall->id]),
        );

        $approvals = $pendingToolCalls->mapWithKeys(fn (ToolCall $toolCall): array => [
            $toolCall->id => $this->approvalForTool($resolvedTools[$toolCall->id], $toolCall),
        ])->whereInstanceOf(Approval::class);

        $gated = $pendingToolCalls->filter(
            fn (ToolCall $toolCall): bool => $approvals->has($toolCall->id)
        );

        $unknown = $decisionIds->diff($pendingIds);

        $missing = array_key_exists('*', $approval)
            ? collect()
            : $gated->pluck('id')->diff($decisionIds);

        if ($unknown->isNotEmpty() || $missing->isNotEmpty()) {
            $message = $unknown->intersect($resolvedToolCallIds)->isNotEmpty()
                ? 'Approval decisions include already-resolved tool call ids.'
                : 'Approval decisions do not match the pending tool calls.';

            throw new ApprovalMismatchException($message, $this->pendingApprovalsFor($gated, $approvals));
        }

        if ($pendingToolCalls->isEmpty()) {
            throw new ApprovalMismatchException('There are no tool calls pending approval.', collect());
        }

        $submittedWithoutInput = $gated->filter(
            fn (ToolCall $toolCall): bool => ($approval[$toolCall->id] ?? null)?->isSubmitted() && $approvals[$toolCall->id]->inputSchema === null
        );

        if ($submittedWithoutInput->isNotEmpty()) {
            throw new ApprovalMismatchException('Values may only be submitted to a pause waiting on input.', $this->pendingApprovalsFor($submittedWithoutInput, $approvals));
        }

        return [$pendingToolCalls, $resolvedTools, $this->validatedArguments($gated, $approval, $approvals, $resolvedTools)];
    }

    /**
     * Resolve the arguments each approved decision runs its tool with, validating them against the input schema the tool declared.
     *
     * @param Collection<int, ToolCall> $gated
     * @param array<string, Decision> $approval
     * @param Collection<string, Approval> $approvals
     * @param Collection<string, ?Tool> $tools
     * @return Collection<string, array<string, mixed>>
     *
     * @throws InvalidToolInputException
     */
    protected function validatedArguments(Collection $gated, array $approval, Collection $approvals, Collection $tools): Collection
    {
        $arguments = [];
        $errors = [];

        foreach ($gated as $toolCall) {
            $decision = $approval[$toolCall->id] ?? $approval['*'];

            if ($decision->isRejected()) {
                continue;
            }

            $tool = $tools[$toolCall->id];
            $inputSchema = $approvals[$toolCall->id]->inputSchema;

            $arguments[$toolCall->id] = $resolved = $this->argumentsForDecision($decision, $toolCall, $approvals[$toolCall->id]);

            // Unlike upstream, an edit is checked even when the pause only waited on approval, because it may replace the values that satisfied the schema.
            if ($tool instanceof RequiresInput && ($inputSchema !== null || $decision->isEdited())) {
                $inputSchema = $this->inputSchemaFor($tool, new Request($resolved, $toolCall->id));
            }

            if ($inputSchema === null) {
                continue;
            }

            foreach ($this->inputValidator($inputSchema, $resolved)->errors()->messages() as $key => $messages) {
                $errors["{$toolCall->id}.{$key}"] = $messages;
            }
        }

        // A retry must answer every pause again, so the error carries all of them rather than only the invalid ones...
        if ($errors !== []) {
            throw InvalidToolInputException::withPendingApprovals($errors, $this->pendingApprovalsFor($gated, $approvals));
        }

        return new Collection($arguments);
    }

    /**
     * Build a validator for the input values a tool declared, ignoring every other argument.
     *
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed> $arguments
     */
    protected function inputValidator(array $inputSchema, array $arguments): ValidatorContract
    {
        return Validator::make(array_intersect_key($arguments, $inputSchema['properties'] ?? []), JsonSchema::rules($inputSchema));
    }

    /**
     * Resolve the approval requirement for a tool call already stripped of caller-only values, or null when it is not gated.
     */
    protected function approvalForTool(?Tool $tool, ToolCall $toolCall): ?Approval
    {
        if (! $tool instanceof Approvable && ! $tool instanceof RequiresInput) {
            return null;
        }

        $request = new Request($toolCall->arguments, $toolCall->id);

        $approval = $tool instanceof Approvable ? $tool->shouldRequestApproval($request) : null;

        if ($tool instanceof RequiresInput && ($inputSchema = $this->outstandingInput($tool, $request)) !== null) {
            return new Approval($approval?->reason, $inputSchema, $approval?->data);
        }

        return $approval;
    }

    /**
     * Get the input schema of a tool whose call is missing values or carries invalid ones, or null once it carries them all.
     *
     * @return null|array<string, mixed>
     */
    protected function outstandingInput(RequiresInput $tool, Request $request): ?array
    {
        $inputSchema = $this->inputSchemaFor($tool, $request);

        return $this->inputValidator($inputSchema, $request->all())->fails() ? $inputSchema : null;
    }

    /**
     * Get the input schema a tool declares for the given request.
     *
     * @return array<string, mixed>
     */
    protected function inputSchemaFor(RequiresInput $tool, Request $request): array
    {
        return (new ObjectSchema($tool->input(new JsonSchemaTypeFactory, $request)))->toSchema();
    }

    /**
     * Generate a unique stream event ID.
     */
    protected function generateEventId(): string
    {
        return strtolower((string) Str::uuid7());
    }

    /**
     * Build an assistant message from the given step response.
     */
    protected function buildAssistantMessage(StepResponse $result): AssistantMessage
    {
        return new AssistantMessage(
            $result->text,
            collect($result->toolCalls),
            $result->replayBlocks,
            $result->replayBlocks !== [] ? $result->meta->provider : null,
        );
    }

    /**
     * Build the recorded step from its provider response.
     */
    protected function buildStep(StepResponse $result): Step
    {
        return (new Step(
            $result->text,
            $result->toolCalls,
            [],
            $result->finishReason,
            $result->usage,
            $result->meta,
            $result->reasoning,
            $result->replayBlocks,
            $result->providerToolCalls,
        ))->withRawResponse($result->raw);
    }

    /**
     * Build the response for a run that ended before any step completed.
     *
     * @param Message[] $newMessages
     */
    protected function emptyResponse(TextProvider $provider, string $model, array $newMessages): TextResponse
    {
        return (new TextResponse('', new TextUsage, new Meta($provider->name(), $model)))
            ->withMessages(collect($newMessages));
    }

    /**
     * Build the final text response from all generated steps.
     *
     * @param Collection<int, Step> $steps
     * @param array<int, Message> $newMessages
     */
    protected function buildFinalResponse(
        Collection $steps,
        array $newMessages,
        ?StepResponse $lastResult,
    ): TextResponse {
        /** @var Step $finalStep A response is built after at least one step was recorded. */
        $finalStep = $steps->last();

        $reasoningText = static::joinReasoning($steps->pluck('reasoning'));

        $totalUsage = $steps->reduce(
            fn (TextUsage $carry, Step $step): TextUsage => $carry->add($step->usage),
            new TextUsage,
        );

        $newMessages = collect($newMessages)->values();

        if ($lastResult?->structured !== null) {
            return (new StructuredTextResponse(
                $lastResult->structured,
                $finalStep->text,
                $totalUsage,
                $finalStep->meta,
            ))->withMessages($newMessages)->withToolCallsAndResults(
                toolCalls: $steps->flatMap(fn (Step $s): array => $s->toolCalls),
                toolResults: $newMessages
                    ->whereInstanceOf(ToolResultMessage::class)
                    ->flatMap(fn (ToolResultMessage $message): Collection => $message->toolResults),
            )->withSteps($steps)->withReasoning($reasoningText)->withRawResponse($lastResult->raw);
        }

        return (new TextResponse(
            $finalStep->text,
            $totalUsage,
            $finalStep->meta,
        ))->withMessages($newMessages)->withSteps($steps)->withReasoning($reasoningText)->withRawResponse($lastResult?->raw);
    }

    /**
     * Ensure at most one tool search wrapper is registered per request.
     *
     * @param array<ProviderTool|Tool> $tools
     */
    protected function ensureSingleToolSearch(array $tools): void
    {
        if (count(array_filter($tools, fn (mixed $tool): bool => $tool instanceof ToolSearch)) > 1) {
            throw new LogicException('Only a single tool search wrapper may be registered per request.');
        }
    }

    /**
     * Drop and log provider tools the provider cannot run, unwrapping tool search into its deferred tools.
     *
     * @param array<ProviderTool|Tool> $tools
     * @return array<ProviderTool|Tool>
     */
    protected function toolsSupportedBy(TextProvider $provider, array $tools): array
    {
        $supported = (new Collection($tools))->flatMap(fn (mixed $tool): array => match (true) {
            $tool instanceof CodeExecution => $provider instanceof SupportsCodeExecution ? [$tool] : [],
            $tool instanceof FileSearch => $provider instanceof SupportsFileSearch ? [$tool] : [],
            $tool instanceof ToolSearch => $provider instanceof SupportsToolSearch ? [$tool] : $tool->tools,
            $tool instanceof WebFetch => $provider instanceof SupportsWebFetch ? [$tool] : [],
            $tool instanceof WebSearch => $provider instanceof SupportsWebSearch ? [$tool] : [],
            $tool instanceof ProviderTool => [],
            default => [$tool],
        })->all();

        $skipped = (new Collection($tools))
            ->filter(fn (mixed $tool): bool => $tool instanceof ProviderTool && ! $tool instanceof ToolSearch && ! in_array($tool, $supported, true))
            ->map(fn (ProviderTool $tool): string => class_basename($tool));

        if ($skipped->isNotEmpty()) {
            Log::warning('AI provider [' . $provider->name() . '] skipped provider tools it does not support: [' . $skipped->implode(', ') . '].');
        }

        return $supported;
    }
}
