<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use function is_null;

trait CompilesStyles
{
    /**
     * Compile the conditional style statement into valid PHP.
     */
    protected function compileStyle(?string $expression): string
    {
        $expression = is_null($expression) ? '([])' : $expression;

        return "style=\"<?php echo e(\\Hypervel\\Support\\Arr::toCssStyles{$expression}, false); ?>\"";
    }
}
