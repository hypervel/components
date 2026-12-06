<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Exceptions;

use Hypervel\Ssh\CommandResult;

class CommandException extends SshException
{
    /**
     * Create a new command exception.
     */
    public function __construct(
        string $message,
        protected ?CommandResult $result = null,
    ) {
        parent::__construct($message, $result?->exitCode() ?? 1);
    }

    /**
     * Get the command result.
     */
    public function result(): ?CommandResult
    {
        return $this->result;
    }
}
