<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use function trim;

trait CompilesFragments
{
    /**
     * The last compiled fragment.
     */
    protected ?string $lastFragment = null;

    /**
     * Compile the fragment statements into valid PHP.
     */
    protected function compileFragment(string $expression): string
    {
        $this->lastFragment = trim($expression, "()'\" ");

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
