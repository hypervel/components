<?php

declare(strict_types=1);

namespace Hypervel\Console\Events;

use Hypervel\Console\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Dispatched inside the command execution boundary, immediately before execution starts.
 *
 * Paired once per command invocation with AfterExecute, including commands that run
 * zero or multiple handler lifecycles. Unlike CommandStarting, this event fires within
 * the command's execution boundary. Commands may disable coroutine execution, so
 * listeners must check before using coroutine-only APIs.
 */
class BeforeExecute
{
    public function __construct(
        public readonly Command $command,
        public readonly InputInterface $input,
    ) {
    }
}
