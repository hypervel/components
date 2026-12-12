<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Events;

use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models\Post;

class PostPublished
{
    /**
     * Create a new event instance.
     */
    public function __construct(
        public Post $post,
    ) {
    }
}
