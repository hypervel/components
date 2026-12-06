<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Exceptions;

use Hypervel\Ssh\CommandResult;

class SudoAuthenticationException extends CommandException
{
    public function __construct(CommandResult $result)
    {
        parent::__construct('Sudo authentication failed for the SSH command.', $result);
    }
}
