<?php

declare(strict_types=1);

namespace Hypervel\Types\Tenancy\OAuthAccount;

use Hypervel\Saloon\Integrations\Tenancy\Models\OAuthAccount;

use function PHPStan\Testing\assertType;

function test(OAuthAccount $account): void
{
    assertType('string', $account->tenant_id);
}
