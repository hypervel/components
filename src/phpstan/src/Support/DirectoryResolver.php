<?php

declare(strict_types=1);

namespace Hypervel\PHPStan\Support;

use PHPStan\File\FileHelper;

use function array_values;
use function glob;
use function Hypervel\Filesystem\glob_quote_prefix;
use function is_dir;
use function strpbrk;

use const GLOB_ONLYDIR;

/**
 * Turns the configured config, migration and schema paths into the directories to scan and watch.
 *
 * It needs no booted application, so the result cache can hash its directories before anything boots.
 *
 * @internal
 */
class DirectoryResolver
{
    /**
     * Resolve configured paths to directories.
     *
     * An existing directory is taken literally, so glob characters in its path are not expanded.
     * A path without glob characters is kept even if it does not exist, so that creating it can be
     * noticed. A glob that matches no directory resolves to nothing. Relative patterns treat their
     * working directory as literal.
     *
     * @param string[] $paths
     *
     * @return list<string>
     */
    public static function resolve(array $paths, FileHelper $fileHelper): array
    {
        $directories = [];

        foreach ($paths as $path) {
            $absolutePath = $fileHelper->absolutizePath($path);

            if (is_dir($absolutePath) || strpbrk($path, '*?[') === false) {
                $matches = [$absolutePath];
            } else {
                $pattern = $absolutePath === $path ? $path : glob_quote_prefix($absolutePath, $fileHelper->absolutizePath(''));
                $matches = glob($pattern, GLOB_ONLYDIR) ?: [];
            }

            foreach ($matches as $directory) {
                $directory = $fileHelper->normalizePath($directory);
                $directories[$directory] = $directory;
            }
        }

        return array_values($directories);
    }
}
