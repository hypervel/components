<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Fixtures\Rules\Modules\Alpha\Tests;

use App\User;

class AppDependencyInModule
{
    public function makeUser(): User
    {
        return new User;
    }
}
