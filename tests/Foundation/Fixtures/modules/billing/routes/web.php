<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;

Route::get('billing', fn () => 'billing home')->name('billing.home');
