<?php

declare(strict_types=1);

namespace Hypervel\View\Compilers\Concerns;

use function explode;
use function ltrim;
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function trim;

trait CompilesUseStatements
{
    /**
     * Compile the use statements into valid PHP.
     */
    protected function compileUse(string $expression): string
    {
        $expression = trim(preg_replace('/[()]/', '', $expression), " '\"");

        // Isolate alias...
        if (str_contains($expression, '{')) {
            $pathWithOptionalModifier = $expression;
            $aliasWithLeadingSpace = '';
        } else {
            $segments = explode(',', $expression);
            $pathWithOptionalModifier = trim($segments[0], " '\"");

            $aliasWithLeadingSpace = isset($segments[1])
                ? ' as ' . trim($segments[1], " '\"")
                : '';
        }

        // Split modifier and path...
        if (str_starts_with($pathWithOptionalModifier, 'function ')) {
            $modifierWithTrailingSpace = 'function ';
            $path = explode(' ', $pathWithOptionalModifier, 2)[1] ?? $pathWithOptionalModifier;
        } elseif (str_starts_with($pathWithOptionalModifier, 'const ')) {
            $modifierWithTrailingSpace = 'const ';
            $path = explode(' ', $pathWithOptionalModifier, 2)[1] ?? $pathWithOptionalModifier;
        } else {
            $modifierWithTrailingSpace = '';
            $path = $pathWithOptionalModifier;
        }

        $path = ltrim($path, '\\');

        return "<?php use {$modifierWithTrailingSpace}\\{$path}{$aliasWithLeadingSpace}; ?>";
    }
}
