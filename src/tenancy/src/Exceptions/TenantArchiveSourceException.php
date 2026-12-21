<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

/**
 * A source file may have changed since the export query selected its row.
 *
 * @internal
 */
class TenantArchiveSourceException extends TenancyException
{
}
