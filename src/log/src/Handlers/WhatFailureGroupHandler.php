<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers;

use Hypervel\Coroutine\Coroutine;
use Monolog\Handler\WhatFailureGroupHandler as MonologWhatFailureGroupHandler;
use Monolog\LogRecord;
use Override;
use Throwable;

use function array_map;
use function array_values;

/**
 * Ignore individual logging failures without suppressing coroutine cancellation.
 */
class WhatFailureGroupHandler extends MonologWhatFailureGroupHandler
{
    /**
     * Send an independent copy of the record to each handler.
     */
    #[Override]
    public function handle(LogRecord $record): bool
    {
        if ($this->processors !== []) {
            $record = $this->processRecord($record);
        }

        foreach ($this->handlers as $handler) {
            try {
                $handler->handle(clone $record);
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }
            }
        }

        return ! $this->bubble;
    }

    /**
     * Process the batch once before sending a copy to each handler.
     */
    #[Override]
    public function handleBatch(array $records): void
    {
        if ($this->processors !== []) {
            $records = array_map($this->processRecord(...), array_values($records));
        }

        foreach ($this->handlers as $handler) {
            try {
                $handler->handleBatch(array_map(static fn (LogRecord $record): LogRecord => clone $record, $records));
            } catch (Throwable $exception) {
                if (Coroutine::causedByCancellation($exception)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Close every handler before propagating the first cancellation.
     */
    #[Override]
    public function close(): void
    {
        $cancellation = null;

        foreach ($this->handlers as $handler) {
            try {
                $handler->close();
            } catch (Throwable $exception) {
                if ($cancellation === null && Coroutine::causedByCancellation($exception)) {
                    $cancellation = $exception;
                }
            }
        }

        if ($cancellation !== null) {
            throw $cancellation;
        }
    }
}
