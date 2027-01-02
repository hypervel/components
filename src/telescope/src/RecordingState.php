<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\Queue\Job;

/**
 * Coroutine-owned Telescope queues and deferred storage state.
 *
 * The state is omitted from copied context so each child that records entries
 * owns its queue and schedules at most one independent deferred store.
 */
class RecordingState implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__telescope.recording_state';

    public ?Job $job = null;

    /**
     * The entries awaiting deferred storage.
     *
     * @var list<IncomingEntry>
     */
    public array $entries = [];

    /**
     * Counts refer to entries in this coroutine's queue only.
     *
     * @var array<string, IncomingEntry>
     */
    public array $hydrations = [];

    /**
     * The entry updates awaiting storage.
     *
     * @var list<EntryUpdate>
     */
    public array $updates = [];

    /**
     * Whether the entry-recording recursion guard is active.
     */
    public bool $processingEntry = false;

    /**
     * Whether deferred storage has been scheduled for this coroutine.
     */
    public bool $storeScheduled = false;

    /**
     * Get the current recording state, creating it on first use.
     */
    public static function current(): self
    {
        return self::existing() ?? CoroutineContext::set(self::CONTEXT_KEY, new self);
    }

    /**
     * Get the recording state without creating it.
     */
    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }
}
