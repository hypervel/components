<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;
use Modules\Billing\Http\Controllers\BillingController;

Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
