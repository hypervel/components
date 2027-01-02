<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

trait CompilesFragments
{
    /**
     * Compile the fragment statements into valid PHP.
     */
    protected function compileFragment(string $expression): string
    {
        return "<?php \$__env->startFragment{$expression}; ?>";
    }

    /**
     * Compile the end-fragment statements into valid PHP.
     */
    protected function compileEndfragment(): string
    {
        return '<?php echo $__env->stopFragment(); ?>';
    }
}
