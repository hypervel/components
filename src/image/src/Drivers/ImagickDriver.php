<?php

declare(strict_types=1);

namespace Hypervel\Image\Drivers;

use Imagick;
use ImagickException;
use Intervention\Image\Drivers\Imagick\Driver as InterventionImagickDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageManagerInterface;

use function max;

class ImagickDriver extends InterventionDriver
{
    /**
     * Create the underlying Intervention image manager.
     */
    protected function createManager(): ImageManagerInterface
    {
        return ImageManager::usingDriver(InterventionImagickDriver::class);
    }

    /**
     * Read the width, height and number of frames the driver would decode, without decoding them.
     *
     * Every frame counts, even though only animations keep theirs: the others are dropped after all of
     * them have been decoded.
     */
    protected function measure(string $contents): ?array
    {
        $image = new Imagick;

        try {
            $image->pingImageBlob($contents);

            $width = $height = 0;

            // A frame can be smaller or larger than the canvas every frame is drawn onto when decoded.
            foreach ($image as $frame) {
                $page = $frame->getImagePage();
                $width = max($width, $page['width'], $frame->getImageWidth());
                $height = max($height, $page['height'], $frame->getImageHeight());
            }

            return [$width, $height, $image->getNumberImages()];
        } catch (ImagickException) {
            // Decoding reports contents that cannot be read.
            return null;
        } finally {
            $image->clear();
        }
    }
}
