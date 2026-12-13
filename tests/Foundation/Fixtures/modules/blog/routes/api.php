<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;

Route::get('blog/posts', fn () => ['posts' => []])->name('blog.api.posts.index');
