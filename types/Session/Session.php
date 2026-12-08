<?php

declare(strict_types=1);

use Hypervel\Contracts\Session\Session;

use function PHPStan\Testing\assertType;

function assertSessionContractTypes(Session $session): void
{
    assertType('42', $session->remember('count', static fn (): int => 42));
}
