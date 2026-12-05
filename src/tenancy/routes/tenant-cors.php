<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;

Route::options('{path?}', fn () => response(status: 204))->where('path', '.*');
