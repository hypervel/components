<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Exceptions\SftpException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function is_dir;
use function ksort;

class LocalDirectory
{
    /** @var array<int|string, SplFileInfo> */
    public readonly array $files;

    /** @var array<int|string, true> */
    public readonly array $directories;

    /**
     * Collect the source files and their directories in one pass, parents first.
     */
    public function __construct(string $localDirectory)
    {
        if (! is_dir($localDirectory)) {
            throw new SftpException("Local directory [{$localDirectory}] does not exist.");
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($localDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $files = [];
        $directories = [];

        foreach ($iterator as $file) {
            $path = $iterator->getSubPathname();

            if ($file->isFile()) {
                $files[$path] = $file;
            } elseif (! $file->isLink() && $file->isDir()) {
                $directories[$path] = true;
            }
        }

        ksort($files);
        $this->files = $files;
        $this->directories = $directories;
    }
}
