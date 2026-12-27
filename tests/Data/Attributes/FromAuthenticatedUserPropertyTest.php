<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Attributes\FromAuthenticatedUserPropertyTest;

use Hypervel\Container\Attributes\CurrentUser;
use Hypervel\Data\Data;
use Hypervel\Foundation\Auth\User;
use Hypervel\Tests\Data\TestCase;

class FromAuthenticatedUserPropertyTest extends TestCase
{
    public function testCanGetAUserPropertyValueBasedUponAKeyDefinedInTheAttribute(): void
    {
        $this->actingAs((new User)->forceFill(['property' => 'value']));

        $dataClass = new class('') extends Data {
            /**
             * Create the data object from a property of the current user.
             */
            public function __construct(
                #[CurrentUser(property: 'property')]
                public string $value,
            ) {
            }
        };

        $this->assertSame('value', $dataClass::from()->value);
    }
}
