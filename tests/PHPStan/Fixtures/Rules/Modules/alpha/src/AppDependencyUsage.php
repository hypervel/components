<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha;

use App\Attributes\AppAttribute;
use App\Post;
use App\User;

#[AppAttribute]
class AppDependencyUsage extends Post
{
    /**
     * @param Post $docPost
     * @return null|User
     */
    public function run(User $user, mixed $docPost): mixed
    {
        User::query();
        Post::query();

        return new User;
    }
}
