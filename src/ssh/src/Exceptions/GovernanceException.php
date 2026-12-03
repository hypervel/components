<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Exceptions;

use Throwable;

class GovernanceException extends SshException
{
    public function __construct(
        string $message = '',
        protected ?string $scope = null,
        protected ?int $waitTimeout = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Get the limit scope that failed.
     */
    public function scope(): ?string
    {
        return $this->scope;
    }

    /**
     * Get the configured wait timeout.
     */
    public function waitTimeout(): ?int
    {
        return $this->waitTimeout;
    }
}
