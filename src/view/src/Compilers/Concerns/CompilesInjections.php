<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use function explode;
use function str_replace;
use function trim;

trait CompilesInjections
{
    /**
     * Compile the inject statements into valid PHP.
     */
    protected function compileInject(string $expression): string
    {
        $segments = explode(',', str_replace(['(', ')'], '', $expression));

        $variable = trim($segments[0], " '\"");

        $service = trim($segments[1]);

        return "<?php \${$variable} = app({$service}); ?>";
    }
}
