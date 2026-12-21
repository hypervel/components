<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Billing;

/**
 * @api
 */
class InvoiceNumber
{
    /**
     * Create a new invoice number instance.
     */
    public function __construct(
        public readonly string $value,
    ) {
    }
}
