<?php

declare(strict_types=1);

namespace Hypervel\Console\View\Components\Mutators;

use function function_exists;
use function preg_quote;
use function preg_replace;

class EnsureRelativePaths
{
    /**
     * Ensure the given string only contains relative paths.
     */
    public function __invoke(string $string): string
    {
        if (function_exists('app') && app()->has('path.base')) {
            // Shorten standalone paths without removing part of another path or URL.
            $string = (string) preg_replace('#(?<![^\s\[({<>\'"])' . preg_quote(app()->projectPath() . '/', '#') . '#', '', $string);
        }

        return $string;
    }
}
