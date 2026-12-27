<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;

Route::get('posts', fn () => ['posts' => []]);
