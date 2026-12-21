<?php

namespace EloquentGetterTypes;

use App\User;

use function PHPStan\Testing\assertType;

function test(User $user): void
{
    // Hypervel preserves numeric column names, which PHP stores as integer keys.
    assertType('array<string>', $user->getCasts());
    // Hypervel: setTouchedRelations() and setAppends() accept any array of names.
    assertType('array<string>', $user->getTouchedRelations());
    assertType('array<string>', $user->getAppends());
    assertType('list<string>', $user->getMutatedAttributes());
}

class UserWithArrayableAttributes extends User
{
    protected function getArrayableAttributes(): array
    {
        assertType('array<string, mixed>', parent::getArrayableAttributes());

        return parent::getArrayableAttributes();
    }
}
