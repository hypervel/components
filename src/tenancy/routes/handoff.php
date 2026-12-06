<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;
use Hypervel\Tenancy\Http\Controllers\ConsumeSessionHandoff;
use Hypervel\Tenancy\TenantSessionHandoff;

Route::get('/_tenancy/handoff/{token}', ConsumeSessionHandoff::class)
    ->middleware('tenancy.session')
    ->name(TenantSessionHandoff::ROUTE_NAME);
