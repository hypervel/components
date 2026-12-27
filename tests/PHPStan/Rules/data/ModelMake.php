<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Data;

// App\User uses SoftDeletes and a default connection, so make() can affect construction.

class ModelMake
{
    use ModelMakeTrait;

    public function make(): ModelMakeTarget
    {
        return ModelMakeTarget::make();
    }

    public function makeStringClass(): ModelMakeTarget
    {
        $class = ModelMakeTarget::class;

        return $class::make();
    }

    public function makeFromTrait(): ModelMakeTarget
    {
        return $this->makeInTrait();
    }
}
