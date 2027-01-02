<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Tracing;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\NonCopyableContext;
use Hypervel\Contracts\View\View;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Events\TransactionBeginning;
use Hypervel\Database\Events\TransactionCommitted;
use Hypervel\Database\Events\TransactionRolledBack;
use Hypervel\Database\TransactionTiming;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;

use function array_key_last;
use function array_pop;
use function array_splice;
use function count;
use function spl_object_id;

/**
 * A fork inherits the active span on its Hub. Only the coroutine that opened a span may close it.
 *
 * @internal
 */
class TracingState implements NonCopyableContext
{
    private const string CONTEXT_KEY = '__sentry.tracing';

    /** @var list<null|array{span: Span, parent: Span}> */
    public array $responses = [];

    /** @var list<array{view: View, span: Span, parent: Span}> */
    public array $views = [];

    /**
     * Completion callbacks can start another transaction on the same connection before the old
     * completion event arrives. Match each span to its outer transaction by timing identity.
     *
     * @var array<int, list<array{timing: ?TransactionTiming, level: ?int, span: Span}>>
     */
    private array $transactions = [];

    /**
     * Get tracing state without allocating it for untraced work.
     */
    public static function existing(): ?self
    {
        return CoroutineContext::get(self::CONTEXT_KEY);
    }

    /**
     * Start tracking spans on first use in this coroutine.
     */
    public static function current(): self
    {
        if (($state = self::existing()) !== null) {
            return $state;
        }

        $state = CoroutineContext::set(self::CONTEXT_KEY, new self);

        if (Coroutine::inCoroutine()) {
            Coroutine::defer($state->cleanup(...));
        }

        return $state;
    }

    /**
     * Restore the response's parent unless this preparation was skipped.
     */
    public function popResponse(): ?Span
    {
        $entry = array_pop($this->responses);

        if ($entry === null) {
            return null;
        }

        SentrySdk::getCurrentHub()->setSpan($entry['parent']);

        return $entry['span'];
    }

    /**
     * Find the innermost span still active at the event's original transaction level.
     */
    public function transactionSpan(QueryExecuted|TransactionBeginning $event): ?Span
    {
        $spans = $this->transactions[spl_object_id($event->connection)] ?? [];
        $owner = $event->connection->transactionTiming($event);
        $level = $event->transactionLevel;

        if ($event instanceof TransactionBeginning && $level !== null) {
            --$level;
        }

        for ($index = count($spans) - 1; $index >= 0; --$index) {
            if ($spans[$index]['timing'] === $owner && ($level === null || $spans[$index]['level'] <= $level)) {
                return $spans[$index]['span'];
            }
        }

        return null;
    }

    /**
     * Record the transaction or savepoint with its original owner.
     */
    public function pushTransaction(TransactionBeginning $event, Span $span): void
    {
        $this->transactions[spl_object_id($event->connection)][] = [
            'timing' => $event->connection->transactionTiming($event),
            'level' => $event->transactionLevel,
            'span' => $span,
        ];
    }

    /**
     * Close the spans that ended together. Walking backwards keeps the newest span at
     * each surviving level if a callback already opened a replacement at the same depth.
     */
    public function finishTransaction(TransactionCommitted|TransactionRolledBack $event): void
    {
        $id = spl_object_id($event->connection);

        if (! isset($this->transactions[$id])) {
            return;
        }

        $spans = &$this->transactions[$id];
        $owner = $event->connection->transactionTiming($event);
        $remaining = $event->transactionLevel;
        $committed = $event instanceof TransactionCommitted;

        for ($index = count($spans) - 1; $index >= 0; --$index) {
            $entry = $spans[$index];

            if ($entry['timing'] !== $owner) {
                continue;
            }

            if ($remaining !== null && $entry['level'] !== null && $entry['level'] <= $remaining) {
                if ($entry['level'] === 1) {
                    break;
                }

                $remaining = $entry['level'] - 1;
                continue;
            }

            if ($index === array_key_last($spans)) {
                array_pop($spans);
            } else {
                array_splice($spans, $index, 1);
            }

            $entry['span']->setStatus($committed ? SpanStatus::ok() : SpanStatus::internalError());
            $entry['span']->finish();

            if ($entry['level'] === 1 || $remaining === null || ($committed && $event->transactionLevel !== 0)) {
                break;
            }
        }

        if ($spans === []) {
            unset($this->transactions[$id]);
        }
    }

    /**
     * Close spans whose terminal events never arrived.
     */
    private function cleanup(): void
    {
        CoroutineContext::forget(self::CONTEXT_KEY);

        while (($entry = array_pop($this->views)) !== null) {
            SentrySdk::getCurrentHub()->setSpan($entry['parent']);
            self::finishAbandonedSpan($entry['span']);
        }

        while ($this->responses !== []) {
            if (($span = $this->popResponse()) !== null) {
                self::finishAbandonedSpan($span);
            }
        }

        foreach ($this->transactions as $spans) {
            while (($entry = array_pop($spans)) !== null) {
                self::finishAbandonedSpan($entry['span']);
            }
        }
    }

    /**
     * Finish an abandoned span as an internal failure.
     */
    private static function finishAbandonedSpan(Span $span): void
    {
        if ($span->getEndTimestamp() === null) {
            $span->setStatus(SpanStatus::internalError());
            $span->finish();
        }
    }
}
