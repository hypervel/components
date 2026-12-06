<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\Http\Controllers\ConsumeImpersonation;
use Hypervel\Tenancy\TenantImpersonation;

Route::get('/_tenancy/impersonation/{token}', ConsumeImpersonation::class)
    ->middleware('tenancy.session')
    ->name(TenantImpersonation::ROUTE_NAME);
