<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use GuzzleHttp\Psr7\ErrorScope;
use Override;
use RuntimeException;
use Symfony\Component\Finder\SplFileInfo;

use function file_get_contents;

/**
 * @TODO: Remove once the minimum symfony/finder version no longer captures
 * other coroutines' warnings during getContents().
 */
class FileInfo extends SplFileInfo
{
    /**
     * Read the file, capturing only warnings from this read.
     */
    #[Override]
    public function getContents(): string
    {
        $path = $this->getPathname();
        $scope = new ErrorScope(E_WARNING);
        $contents = $scope->run(static fn (): string|false => @file_get_contents($path));

        if ($contents === false) {
            throw new RuntimeException($scope->getError() ?? "Unable to read file at path {$path}.");
        }

        return $contents;
    }
}
