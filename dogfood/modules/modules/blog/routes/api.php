<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;
use Modules\Blog\Http\Controllers\PostController;

Route::get('/blog/posts', [PostController::class, 'apiIndex'])->name('blog.api.posts');
