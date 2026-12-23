<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Reflection;

/**
 * Describe an Eloquent builder's macro() or mixin(), which both its __call() and __callStatic() accept.
 */
class MacroRegistrationMethodReflection extends ForwardedMethodReflection
{
    /**
     * Determine whether the method is static.
     */
    public function isStatic(): bool
    {
        return true;
    }
}
