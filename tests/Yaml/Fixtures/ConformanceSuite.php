<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Fixtures;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

use function strlen;
use function substr;

class ConformanceSuite
{
    /**
     * Provide published fixture directories under their complete case identifiers.
     *
     * @return iterable<string, array{string}>
     */
    public static function cases(): iterable
    {
        $directory = __DIR__ . '/Conformance';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getFilename() === 'in.yaml') {
                $name = substr($file->getPath(), strlen($directory) + 1);

                yield $name => [$file->getPath()];
            }
        }
    }
}
