<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers;

use Hypervel\Log\LogState;
use Monolog\Handler\FingersCrossedHandler as MonologFingersCrossedHandler;
use Monolog\LogRecord;
use Monolog\ResettableInterface;
use Override;
use WeakMap;

use function array_filter;
use function array_shift;
use function array_values;
use function count;
use function end;

class FingersCrossedHandler extends MonologFingersCrossedHandler
{
    #[Override]
    public function activate(): void
    {
        $state = $this->state();

        if ($this->stopBuffering) {
            $state->buffering = false;
        }

        // Move the current batch before invoking user handlers. Re-entrant
        // records must remain in the new buffer when buffering is resumed.
        $buffer = $state->buffer;
        $state->buffer = [];

        $this->getHandler(end($buffer) ?: null)->handleBatch($buffer);
    }

    #[Override]
    public function handle(LogRecord $record): bool
    {
        if (count($this->processors) > 0) {
            $record = $this->processRecord($record);
        }

        $state = $this->state();

        if ($state->buffering) {
            $state->buffer[] = $record;

            if ($this->bufferSize > 0 && count($state->buffer) > $this->bufferSize) {
                array_shift($state->buffer);
            }

            if ($this->activationStrategy->isHandlerActivated($record)) {
                $this->activate();
            }
        } else {
            $this->getHandler($record)->handle($record);
        }

        return $this->bubble === false;
    }

    #[Override]
    public function close(): void
    {
        $this->flushBuffer();
        $this->getHandler()->close();
    }

    #[Override]
    public function reset(): void
    {
        $this->flushBuffer();
        $this->resetProcessors();

        if ($this->getHandler() instanceof ResettableInterface) {
            $this->getHandler()->reset();
        }
    }

    #[Override]
    public function clear(): void
    {
        $this->takeBuffer();

        $this->resetProcessors();

        if ($this->getHandler() instanceof ResettableInterface) {
            $this->getHandler()->reset();
        }
    }

    /**
     * Get this handler's buffer for the current coroutine.
     */
    private function state(): FingersCrossedState
    {
        $state = LogState::current();
        $state->buffers ??= new WeakMap;

        return $state->buffers[$this] ??= new FingersCrossedState;
    }

    /**
     * Detach the buffer before calling handlers that may log again.
     *
     * @return list<LogRecord>
     */
    private function takeBuffer(): array
    {
        $buffers = LogState::existing()?->buffers;
        if (! isset($buffers[$this])) {
            return [];
        }

        $buffer = $buffers[$this]->buffer;
        unset($buffers[$this]);

        return $buffer;
    }

    /**
     * Forward buffered records that meet the passthrough level.
     */
    private function flushBuffer(): void
    {
        $buffer = $this->takeBuffer();
        if ($this->passthruLevel !== null && $buffer !== []) {
            $passthruLevel = $this->passthruLevel;
            $buffer = array_values(array_filter(
                $buffer,
                static fn (LogRecord $record): bool => $passthruLevel->includes($record->level)
            ));

            if ($buffer !== []) {
                $this->getHandler(end($buffer))->handleBatch($buffer);
            }
        }
    }
}
