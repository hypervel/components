<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Policies;

use Hypervel\Tests\Foundation\Fixtures\Modules\Blog\Models\Post;

class PostPolicy
{
    /**
     * Determine whether the user can view the post.
     */
    public function view(mixed $user, Post $post): bool
    {
        return true;
    }
}
