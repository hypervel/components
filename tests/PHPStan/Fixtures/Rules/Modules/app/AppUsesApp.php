<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\App;

use App\User;

class AppUsesApp
{
    public function makeUser(): User
    {
        return new User;
    }
}
