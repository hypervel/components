<?php

declare(strict_types=1);

namespace Modules\Blog\Contracts;

class PostSummary
{
    public static function label(): string
    {
        return 'blog-posts';
    }
}
