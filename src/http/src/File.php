<?php

declare(strict_types=1);

namespace Hypervel\Http;

use Symfony\Component\HttpFoundation\File\File as SymfonyFile;

class File extends SymfonyFile
{
    use FileHelpers;

    /**
     * Move the file to a new location.
     */
    public function move(string $directory, ?string $name = null): SymfonyFile
    {
        return $this->renameTo($this->getTargetFile($directory, $name));
    }
}
