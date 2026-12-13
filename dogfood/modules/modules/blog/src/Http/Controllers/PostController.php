<?php

declare(strict_types=1);

namespace Modules\Blog\Http\Controllers;

use Hypervel\Support\Facades\Config;

class PostController
{
    public function index(): string
    {
        return (string) view('blog::posts.index', [
            'title' => Config::string('blog.title'),
        ])->render();
    }

    /**
     * @return array{title: string, per_page: int}
     */
    public function apiIndex(): array
    {
        return [
            'title' => Config::string('blog.title'),
            'per_page' => Config::integer('blog.per_page'),
        ];
    }
}
