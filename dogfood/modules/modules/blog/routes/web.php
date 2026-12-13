<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;
use Modules\Blog\Http\Controllers\PostController;

Route::get('/blog', [PostController::class, 'index'])->name('blog.index');
