<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features;

use Hypervel\Console\Command;
use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Notifications\Notification;
use Sentry\CheckIn;
use Sentry\State\Scope;
use Sentry\Tracing\Span;
use WeakMap;

/**
 * Operations that Sentry integrations started in this coroutine.
 *
 * @internal
 */
class FeatureState implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__sentry.feature_state';

    /** @var array<class-string, list<array{span: Span, parent: ?Span}>> */
    public array $spans = [];

    /** @var array<class-string, array<string, Span>> */
    public array $localSpans = [];

    /** @var array<class-string, int> */
    public array $scopeCounts = [];

    /** @var array<class-string, true> */
    public array $cleanupRegistered = [];

    /** @var list<null|int> null marks a single key, which can report a hit or miss. */
    public array $cacheRemainingEvents = [];

    /** @var list<Notification> */
    public array $notificationOwners = [];

    /** @var list<array{job: Job, span: ?Span, ended: bool}> */
    public array $jobFrames = [];

    /** @var null|WeakMap<Command, Scope> */
    public ?WeakMap $commandScopeOwners = null;

    /** @var array<string, CheckIn> */
    public array $scheduledCheckIns = [];

    /**
     * Get or create the state for this coroutine.
     */
    public static function current(): self
    {
        return self::existing() ?? CoroutineContext::set(self::CONTEXT_KEY, new self);
    }

    /**
     * Get tracking state without allocating it for unmatched terminal events.
     */
    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }
}
