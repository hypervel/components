<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;

Route::get('reports', fn () => 'reports home')->name('reports.home');
