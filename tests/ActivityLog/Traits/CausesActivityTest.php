<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Traits;

use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;

class CausesActivityTest extends TestCase
{
    public function testCanGetAllActivityForTheCauser(): void
    {
        $causer = User::query()->firstOrFail();

        activity()->by($causer)->log('perform activity');
        activity()->by($causer)->log('perform another activity');

        $this->assertCount(2, $causer->activitiesAsCauser);
    }
}
