<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Nette\PhpGenerator\PhpNamespace;

use function str_contains;

class Imports
{
    /**
     * Reuse local names and existing aliases before adding an import.
     */
    public static function add(PhpNamespace $namespace, string $class): string
    {
        $name = $namespace->simplifyName($class);

        if (str_contains($name, '\\')) {
            $namespace->addUse($class);
            $name = $namespace->simplifyName($class);
        }

        return $name;
    }
}
