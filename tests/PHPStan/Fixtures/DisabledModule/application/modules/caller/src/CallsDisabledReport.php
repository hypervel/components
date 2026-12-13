<?php

declare(strict_types=1);

namespace DisabledModuleFixture\Caller;

use Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Models\Report;

class CallsDisabledReport
{
    public function inspect(Report $report): void
    {
    }
}
