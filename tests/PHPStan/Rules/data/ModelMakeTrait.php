<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Data;

// App\User uses SoftDeletes and a default connection, so make() can affect construction.

trait ModelMakeTrait
{
    protected function makeInTrait(): ModelMakeTarget
    {
        return ModelMakeTarget::make();
    }
}
