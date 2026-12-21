<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Http\Controllers;

class PostController
{
    public function index(): string
    {
        return 'posts';
    }
}
