<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers\Concerns;

use Closure;
use Hypervel\Ai\Ai;
use Hypervel\Ai\Approvals\Decision;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\ClaimsPendingApprovals;
use Hypervel\Ai\Contracts\Conversational;
use Hypervel\Ai\Contracts\ConversationStore;
use Hypervel\Ai\Contracts\HasSkills;
use Hypervel\Ai\Contracts\HasStructuredOutput;
use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Events\AgentFailed;
use Hypervel\Ai\Events\AgentPrompted;
use Hypervel\Ai\Events\PromptingAgent;
use Hypervel\Ai\Events\ToolApprovalRequested;
use Hypervel\Ai\Events\ToolApprovalResolved;
use Hypervel\Ai\Exceptions\ApprovalNotResumableException;
use Hypervel\Ai\Gateway\RunContext;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Middleware\RememberConversation;
use Hypervel\Ai\Prompts\AgentPrompt;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\Providers\Tools\ToolSearch;
use Hypervel\Ai\Responses\AgentResponse;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Responses\StructuredAgentResponse;
use Hypervel\Ai\Responses\StructuredTextResponse;
use Hypervel\Ai\Responses\TextResponse;
use Hypervel\Ai\Tools\AgentTool;
use Hypervel\Ai\Tools\LoadSkill;
use Hypervel\Ai\Tools\McpServerTool;
use Hypervel\Ai\Tools\McpTool;
use Hypervel\JsonSchema\JsonSchemaTypeFactory;
use Hypervel\Support\Str;
use LogicException;
use Throwable;

use function array_map;
use function Hypervel\Ai\pipeline;
use function iterator_to_array;

/**
 * @phpstan-import-type AgentToolInput from HasTools
 */
trait GeneratesText
{
    use ResumesToolApprovals;

    /**
     * Invoke the given agent.
     */
    public function prompt(AgentPrompt $prompt): AgentResponse
    {
        $invocationId = $prompt->invocationId ?? (string) Str::uuid7();

        $resolvedApprovalResults = null;

        try {
            $prompt->captureConversation();

            $response = pipeline()
                ->send($prompt)
                ->through($this->gatherMiddlewareFor($prompt->agent))
                ->then(function (AgentPrompt $prompt) use ($invocationId, &$resolvedApprovalResults): TextResponse {
                    if ($this->events->hasListeners(PromptingAgent::class)) {
                        $this->events->dispatch(new PromptingAgent($invocationId, $prompt));
                    }

                    $agent = $prompt->agent;

                    $messages = $this->withoutForeignReplayBlocks([
                        ...($prompt->messages ?? []),
                        ...$prompt->conversationMessages(),
                    ]);

                    if (! $prompt->hasApprovalDecisions()) {
                        $messages[] = new UserMessage($prompt->prompt, $prompt->attachments->all());
                    }

                    $schema = $agent instanceof HasStructuredOutput ? $agent->schema(new JsonSchemaTypeFactory) : null;
                    $instructions = (string) $agent->instructions();
                    $tools = $this->resolveTools($prompt);
                    $approval = $this->resumableApprovalFor($prompt, $messages, $tools);
                    $options = TextGenerationOptions::forAgent($agent);

                    if ($prompt->middleware !== []) {
                        $options = $options->withMiddleware($prompt->middleware);
                    }

                    $response = $this->textGenerationLoop()->generate(
                        $this,
                        $prompt->model,
                        $instructions,
                        $messages,
                        $tools,
                        $schema,
                        $options,
                        $prompt->timeout,
                        $approval,
                        $this->approvalResultRecorderFor($prompt, $approval, $resolvedApprovalResults),
                        $this->prepareRunContext($invocationId, $prompt, $approval),
                    );

                    if ($response->hasPendingApprovals()) {
                        $this->throwIfNotResumable($prompt);
                    }

                    // Empty schemas included, so prompt()'s declared structured return type always holds...
                    $agentResponse = $agent instanceof HasStructuredOutput
                        ? (new StructuredAgentResponse(
                            $invocationId,
                            $response instanceof StructuredTextResponse ? $response->structured : [],
                            $response->text,
                            $response->usage,
                            $response->meta,
                        ))
                            ->withMessages($response->messages)
                            ->withToolCallsAndResults($response->toolCalls, $response->toolResults)
                            ->withSteps($response->steps)
                            ->withReasoning($response->reasoning)
                            ->withRawResponse($response->raw)
                        : (new AgentResponse($invocationId, $response->text, $response->usage, $response->meta))
                            ->withMessages($response->messages)
                            ->withToolCallsAndResults($response->toolCalls, $response->toolResults)
                            ->withSteps($response->steps)
                            ->withReasoning($response->reasoning)
                            ->withRawResponse($response->raw);

                    $agentResponse->withPendingApprovals($response->pendingApprovals);

                    return $agentResponse;
                });
        } catch (Throwable $exception) {
            // Keep the original exception, including cancellation, as previous if failure reporting throws.
            try {
                throw $exception;
            } finally {
                $this->recordAgentFailure($invocationId, $prompt, $exception);
            }
        }

        if ($this->events->hasListeners(AgentPrompted::class)) {
            $this->events->dispatch(
                new AgentPrompted($invocationId, $prompt, $response)
            );
        }

        if ($response->hasPendingApprovals() && $this->events->hasListeners(ToolApprovalRequested::class)) {
            $this->events->dispatch(new ToolApprovalRequested(
                $invocationId,
                $prompt->agent,
                $response->pendingApprovals,
                $response->conversationId,
                $response->conversationUser,
            ));
        }

        if ($resolvedApprovalResults !== null && $this->events->hasListeners(ToolApprovalResolved::class)) {
            $this->events->dispatch(new ToolApprovalResolved(
                $invocationId,
                $prompt->agent,
                $resolvedApprovalResults,
                $response->conversationId,
                $response->conversationUser,
            ));
        }

        return $response;
    }

    /**
     * Gather the internal run middleware for the given agent.
     *
     * @return list<Closure|RememberConversation>
     */
    protected function gatherMiddlewareFor(Agent $agent): array
    {
        $middleware = Ai::hasFakeGatewayFor($agent::class) ? [function (AgentPrompt $prompt, Closure $next): AgentResponse|StreamableAgentResponse {
            Ai::recordPrompt($prompt);

            return $next($prompt);
        }] : [];

        if (RememberConversation::appliesTo($agent)) {
            $middleware[] = new RememberConversation(resolve(ConversationStore::class), $this);
        }

        return $middleware;
    }

    /**
     * Resolve the tools for the given prompt, wrapping any agent instances as tools.
     *
     * @return array<int, ProviderTool|Tool>
     */
    protected function resolveTools(AgentPrompt $prompt): array
    {
        return array_map(
            fn (mixed $tool): mixed => $this->resolveTool($tool),
            $prompt->tools ?? $this->declaredTools($prompt->agent),
        );
    }

    /**
     * Get the tools the agent declares, including the tool that loads its skills.
     *
     * @return list<AgentToolInput>
     */
    protected function declaredTools(Agent $agent): array
    {
        $tools = $agent instanceof HasTools ? iterator_to_array($agent->tools(), false) : [];

        return $agent instanceof HasSkills ? LoadSkill::mergeInto($tools, $agent) : $tools;
    }

    /**
     * Resolve a tool returned by the agent into a native tool instance when needed.
     */
    protected function resolveTool(mixed $tool): mixed
    {
        return match (true) {
            $tool instanceof Agent => new AgentTool($tool),
            $tool instanceof Tool => $tool,
            $tool instanceof ToolSearch => $tool->withTools(
                array_map(fn (mixed $nested): mixed => $this->resolveTool($nested), $tool->tools),
            ),
            McpTool::supports($tool) => new McpTool($tool),
            McpServerTool::supports($tool) => new McpServerTool($tool),
            default => $tool,
        };
    }

    /**
     * Build the run's context, letting a remembered conversation claim and record the approval decisions the run resumes.
     *
     * @param null|array<string, Decision> $approval
     */
    protected function prepareRunContext(string $invocationId, AgentPrompt $prompt, ?array $approval): RunContext
    {
        $conversationId = $approval !== null && RememberConversation::appliesTo($prompt->agent)
            ? $prompt->conversationSelection()?->conversationId
            : null;

        if ($conversationId === null) {
            return $this->runContextFor($invocationId, $prompt);
        }

        $store = resolve(ConversationStore::class);

        // Checked before the context is published, so an unsupported store fails like any other pre-run error.
        if (! $store instanceof ClaimsPendingApprovals) {
            throw new LogicException('Conversation store [' . $store::class . '] must implement [' . ClaimsPendingApprovals::class . '] to resume stored tool approvals.');
        }

        // Unlike upstream, the resumed approvals are claimed through the store instead of a separate result recorder.
        return $this->runContextFor($invocationId, $prompt)->withApprovalStore($store, $conversationId);
    }

    /**
     * Build the context that identifies this run and reports its step and tool events.
     */
    protected function runContextFor(string $invocationId, AgentPrompt $prompt): RunContext
    {
        return tap(
            new RunContext($invocationId, $prompt->agent, $this, $prompt->model, $this->events, $prompt->contextRunner()),
            fn (RunContext $context) => $prompt->setRunContext($context),
        );
    }

    /**
     * Dispatch the terminal failure event for a run, unless the caller may still retry it against another provider.
     */
    protected function recordAgentFailure(string $invocationId, AgentPrompt $prompt, Throwable $exception, bool $retryable = true): void
    {
        // Failure is terminal when another attempt is unavailable or would repeat tool execution.
        if ($retryable && $prompt->willRetry($exception)) {
            return;
        }

        if ($this->events->hasListeners(AgentFailed::class)) {
            $this->events->dispatch(
                new AgentFailed($invocationId, $prompt, $exception)
            );
        }
    }

    /**
     * Throw when a pause has surfaced on a prompt that cannot be resumed from persisted or replayed history.
     */
    protected function throwIfNotResumable(AgentPrompt $prompt): void
    {
        // An ad-hoc history replays from the client, even when the first turn carried no messages...
        if (! $prompt->agent instanceof Conversational && $prompt->messages === null) {
            throw ApprovalNotResumableException::make();
        }
    }
}
