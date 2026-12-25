<?php

declare(strict_types=1);

namespace Hypervel\Http\Testing;

use LogicException;

use function call_user_func;
use function fstat;
use function function_exists;
use function fwrite;
use function imagecolorallocate;
use function imagecreate;
use function imagecreatetruecolor;
use function in_array;
use function is_string;
use function ob_get_clean;
use function ob_start;
use function pathinfo;
use function strtolower;
use function tmpfile;

class FileFactory
{
    /**
     * Create a new fake file.
     */
    public function create(string $name, string|int $kilobytes = 0, ?string $mimeType = null): File
    {
        if (is_string($kilobytes)) {
            return $this->createWithContent($name, $kilobytes);
        }

        return tap(new File($name, tmpfile()), function ($file) use ($kilobytes, $mimeType) {
            $file->sizeToReport = $kilobytes * 1024;
            $file->mimeTypeToReport = $mimeType;
        });
    }

    /**
     * Create a new fake file with content.
     */
    public function createWithContent(string $name, string $content): File
    {
        $tmpfile = tmpfile();

        fwrite($tmpfile, $content);

        return tap(new File($name, $tmpfile), function ($file) use ($tmpfile) {
            // @phpstan-ignore offsetAccess.nonOffsetAccessible (an open temporary file can be inspected)
            $file->sizeToReport = fstat($tmpfile)['size'];
        });
    }

    /**
     * Create a new fake image.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     *
     * @throws LogicException
     */
    public function image(string $name, int $width = 10, int $height = 10): File
    {
        return new File($name, $this->generateImage(
            $width,
            $height,
            pathinfo($name, PATHINFO_EXTENSION)
        ));
    }

    /**
     * Generate a dummy image of the given width and height.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @return resource
     *
     * @throws LogicException
     */
    protected function generateImage(int $width, int $height, string $extension): mixed
    {
        if (! function_exists('imagecreatetruecolor')) {
            throw new LogicException('GD extension is not installed.');
        }

        return tap(tmpfile(), function ($temp) use ($width, $height, $extension) {
            ob_start();

            $extension = in_array($extension, ['jpeg', 'png', 'gif', 'webp', 'wbmp', 'bmp'])
                ? strtolower($extension)
                : 'jpeg';

            if ($extension === 'gif') {
                // Encoding a truecolor image as a GIF can start threads that make later child process waits hang.
                $image = imagecreate($width, $height);
                imagecolorallocate($image, 0, 0, 0);
            } else {
                $image = imagecreatetruecolor($width, $height);
            }

            if (! function_exists($functionName = "image{$extension}")) {
                ob_get_clean();

                throw new LogicException("{$functionName} function is not defined and image cannot be generated.");
            }

            call_user_func($functionName, $image);

            fwrite($temp, ob_get_clean());
        });
    }
}
