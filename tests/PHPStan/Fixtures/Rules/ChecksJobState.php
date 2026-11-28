<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Facades\DB;
use Throwable;

trait ChecksJobState
{
    public function handle(): void
    {
        $GLOBALS['jobRuns'] = 1;
        Model::preventLazyLoading();
        __('lang.missing_from_job_trait');

        try {
            DB::select('select 1');
        } catch (Throwable) {
            return;
        }

        try {
            DB::select('select 2');
        } catch (Throwable) { // @phpstan-ignore hypervel.cancellation.swallowed (exercise a trait-local ignore across both consuming jobs)
            return;
        }
    }
}
