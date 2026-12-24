<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use function is_null;

trait CompilesClasses
{
    /**
     * Compile the conditional class statement into valid PHP.
     */
    protected function compileClass(?string $expression): string
    {
        $expression = is_null($expression) ? '([])' : $expression;

        return "class=\"<?php echo e(\\Hypervel\\Support\\Arr::toCssClasses{$expression}, false); ?>\"";
    }
}
