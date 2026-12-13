<?php

declare(strict_types=1);

use Hypervel\Support\Facades\Route;

Route::get('blog', fn () => 'blog home')->name('blog.home');

Route::get('blog/posts/{post_id}', fn (string $post_id) => 'post ' . $post_id)->name('blog.posts.show');
