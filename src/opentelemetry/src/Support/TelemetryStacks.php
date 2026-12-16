<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Support;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;

/**
 * Keep ownership of nested operations in the coroutine that started them.
 *
 * @internal
 */
final class TelemetryStacks implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__opentelemetry.stacks';

    /** @var list<ConsoleTelemetryState> */
    public array $commands = [];

    /** @var list<SchedulerTelemetryState> */
    public array $tasks = [];

    /** @var list<ViewTelemetryState> */
    public array $views = [];

    /** @var list<WebSocketTelemetryState> */
    public array $messages = [];

    /**
     * Get or create the current coroutine's stacks.
     */
    public static function current(): self
    {
        return self::existing() ?? CoroutineContext::set(self::CONTEXT_KEY, new self);
    }

    /**
     * Get the stacks without allocating them for unmatched events.
     */
    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }

    /**
     * Release the stacks after the last operation, including outside coroutines.
     */
    public function forgetIfEmpty(): void
    {
        if ($this->commands === [] && $this->tasks === [] && $this->views === [] && $this->messages === []) {
            CoroutineContext::forget(self::CONTEXT_KEY);
        }
    }
}
