<?php

declare(strict_types=1);

namespace Hypervel\Http;

use GuzzleHttp\Psr7\ErrorScope;
use Hypervel\Support\Str;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\File as SymfonyFile;

use function chmod;
use function getimagesize;
use function rename;
use function rtrim;
use function sprintf;
use function strip_tags;
use function umask;

trait FileHelpers
{
    /**
     * The cache copy of the file's hash name.
     */
    protected ?string $hashName = null;

    /**
     * Get the fully-qualified path to the file.
     */
    public function path(): string
    {
        return $this->getRealPath();
    }

    /**
     * Rename the file, capturing only warnings from this call.
     */
    private function renameTo(SymfonyFile $target): SymfonyFile
    {
        $source = $this->getPathname();
        $destination = (string) $target;
        $scope = new ErrorScope(E_WARNING);

        // A cross-device move can succeed even when copying permissions raises a warning.
        if (! $scope->run(static fn (): bool => @rename($source, $destination))) {
            $error = $scope->getError();

            throw new FileException(sprintf(
                'Could not move the file "%s" to "%s"%s.',
                $source,
                $destination,
                $error === null ? '' : ' (' . strip_tags($error) . ')'
            ));
        }

        @chmod($destination, 0o666 & ~umask());

        // Keep chained moves on this path while preserving custom target classes.
        return $target::class === SymfonyFile::class ? new File($destination, false) : $target;
    }

    /**
     * Get the file's extension.
     */
    public function extension(): ?string
    {
        return $this->guessExtension();
    }

    /**
     * Get a filename for the file.
     */
    public function hashName(?string $path = null): string
    {
        if ($path !== null && $path !== '') {
            $path = rtrim($path, '/') . '/';
        }

        $hash = $this->hashName ?: $this->hashName = Str::random(40);

        if ($extension = $this->guessExtension()) {
            $extension = '.' . $extension;
        }

        return $path . $hash . $extension;
    }

    /**
     * Get the dimensions of the image (if applicable).
     *
     * @return null|array{0: int, 1: int, 2: int, 3?: string, bits?: int, channels?: int, mime: string, width_unit?: string, height_unit?: string}
     */
    public function dimensions(): ?array
    {
        return @getimagesize($this->getRealPath()) ?: null;
    }
}
