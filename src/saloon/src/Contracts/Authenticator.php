<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Contracts;

use Hypervel\Saloon\Http\PendingRequest;

interface Authenticator
{
    /**
     * Apply the authentication to the request.
     *
     * @param PendingRequest<mixed> $pendingRequest
     */
    public function set(PendingRequest $pendingRequest): void;
}
