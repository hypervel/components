<?php

declare(strict_types=1);

namespace Hypervel\View;

use function explode;
use function str_contains;
use function str_replace;

class ViewName
{
    /**
     * Normalize the given view name.
     */
    public static function normalize(string $name): string
    {
        $delimiter = ViewFinderInterface::HINT_PATH_DELIMITER;

        if (! str_contains($name, $delimiter)) {
            return str_replace('/', '.', $name);
        }

        [$namespace, $name] = explode($delimiter, $name);

        return $namespace . $delimiter . str_replace('/', '.', $name);
    }
}
