<?php

declare(strict_types=1);

namespace DisabledModuleFixture\App;

use Hypervel\Support\Facades\DB;
use Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Models\Report;

use function PHPStan\Testing\assertType;

class UsesDisabledModule
{
    public function inspect(Report $report): void
    {
        // Columns from the disabled module's migration resolve.
        assertType('string', $report->name);
        $_ = $report->nonexistent;

        // Views and translations from the disabled module resolve.
        view('reports::summary');
        view('reports::missing');
        __('reports::messages.summary');
        __('reports::messages.missing');

        // Config from the disabled module is typed.
        assertType("'pdf'", config('reports.format'));

        // Table ownership from the disabled module's migration is enforced.
        DB::table('reports');
    }
}
