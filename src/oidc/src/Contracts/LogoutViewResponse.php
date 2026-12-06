<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Contracts;

use Hypervel\Contracts\Support\Responsable;

interface LogoutViewResponse extends Responsable
{
    /**
     * Supply the current identity and original parameters to the confirmation form.
     *
     * @param array<string, mixed> $parameters
     */
    public function withParameters(array $parameters = []): static;
}
