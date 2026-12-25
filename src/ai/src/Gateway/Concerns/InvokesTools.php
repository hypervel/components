<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Exceptions\ToolExecutionException;
use Hypervel\Ai\Gateway\ParentInvocation;
use Hypervel\Ai\Gateway\RunContext;
use Hypervel\Ai\Providers\Tools\ProviderTool;
use Hypervel\Ai\Providers\Tools\ToolSearch;
use Hypervel\Ai\Tools\AgentTool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Ai\Tools\Response;
use Hypervel\Ai\Tools\ToolNameResolver;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Str;
use Hypervel\Validation\ValidationException;
use Throwable;

use function hrtime;
use function implode;
use function mb_check_encoding;
use function mb_scrub;

trait InvokesTools
{
    use MeasuresDuration;

    /**
     * Execute the given tool with the given arguments.
     *
     * @param array<string, mixed> $arguments
     */
    protected function invokeTool(Tool $tool, array $arguments, ?string $toolCallId = null, ?RunContext $context = null): Response
    {
        $toolInvocationId = (string) Str::uuid7();

        // Any agent prompted while this tool runs, however it was reached, is a child of this tool call...
        return ParentInvocation::within($context?->invocationId, $toolInvocationId, function () use ($tool, $arguments, $toolCallId, $toolInvocationId, $context): Response {
            $context?->invokingTool($tool, $arguments, $toolInvocationId);

            $startedAt = hrtime(true);

            // Only the handler itself may fail the tool call, so a listener that throws is never reported as a tool failure...
            try {
                $result = $tool->handle(new Request($arguments, $toolCallId, $toolInvocationId));
            } catch (Throwable $exception) {
                // Validation failures are returned to the model so it can correct the arguments and retry. Unlike upstream, a
                // sub-agent's validation failure comes from its own run, so it fails the tool call, as the streamed path does...
                if ($exception instanceof ValidationException && ! $tool instanceof AgentTool) {
                    $result = implode(' ', $exception->validator->errors()->all()) ?: $exception->getMessage();
                } else {
                    // Keep the original exception, including cancellation, as previous if failure reporting throws.
                    try {
                        // Unlike upstream, cancellation is not wrapped, so the caller never recovers it as the tool's own failure.
                        throw Coroutine::causedByCancellation($exception) ? $exception : new ToolExecutionException($exception);
                    } finally {
                        $context?->toolFailed($tool, $arguments, $exception, $toolInvocationId, $this->elapsedMilliseconds($startedAt));
                    }
                }
            }

            $context?->toolInvoked($tool, $arguments, $result, $toolInvocationId, $this->elapsedMilliseconds($startedAt));

            // A truncated UTF-8 character can break the next request and prevent the turn from being saved.
            $text = (string) $result;

            return new Response(
                mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8'),
                $result instanceof Response ? $result->data : null,
            );
        });
    }

    /**
     * Find a tool by its name from the given tools array.
     *
     * @param array<array-key, ProviderTool|Tool> $tools
     */
    protected function findTool(string $name, array $tools): ?Tool
    {
        foreach ($tools as $tool) {
            if ($tool instanceof ToolSearch) {
                if ($nested = $this->findTool($name, $tool->tools)) {
                    return $nested;
                }

                continue;
            }

            if ($tool instanceof Tool && ToolNameResolver::resolve($tool) === $name) {
                return $tool;
            }
        }

        return null;
    }
}
