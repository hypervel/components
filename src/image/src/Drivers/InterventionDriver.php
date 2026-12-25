<?php

declare(strict_types=1);

namespace Hypervel\Image\Drivers;

use finfo;
use Hypervel\Contracts\Image\Driver;
use Hypervel\Contracts\Image\Transformation;
use Hypervel\Image\ImageException;
use Hypervel\Image\ImageOutputOptions;
use Hypervel\Image\ImagePipeline;
use Hypervel\Image\Transformations\Blur;
use Hypervel\Image\Transformations\Contain;
use Hypervel\Image\Transformations\Cover;
use Hypervel\Image\Transformations\Crop;
use Hypervel\Image\Transformations\FlipHorizontally;
use Hypervel\Image\Transformations\FlipVertically;
use Hypervel\Image\Transformations\Grayscale;
use Hypervel\Image\Transformations\Orient;
use Hypervel\Image\Transformations\Resize;
use Hypervel\Image\Transformations\Rotate;
use Hypervel\Image\Transformations\Scale;
use Hypervel\Image\Transformations\Sharpen;
use Hypervel\Support\Attributes\BootOnly;
use Intervention\Image\Direction;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\BmpEncoder;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\HeicEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\JxlEncoder;
use Intervention\Image\Encoders\MediaTypeEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;

use function abs;
use function class_exists;
use function cos;
use function count;
use function deg2rad;
use function getimagesizefromstring;
use function in_array;
use function intdiv;
use function max;
use function round;
use function sin;
use function substr;

abstract class InterventionDriver implements Driver
{
    /**
     * The registered transformation handlers.
     *
     * @var array<class-string<Transformation>, callable>
     */
    protected array $transformationHandlers = [];

    /**
     * The Intervention image manager instance.
     */
    protected ImageManagerInterface $manager;

    /**
     * Create a new Intervention driver instance.
     *
     * @param null|int $maxPixels the most pixels an image may hold once decoded, counting every frame
     */
    public function __construct(protected ?int $maxPixels = null)
    {
        $this->ensureRequirementsAreMet();
        $this->manager = $this->createManager();
    }

    /**
     * Create the underlying Intervention image manager.
     */
    abstract protected function createManager(): ImageManagerInterface;

    /**
     * Read the width, height and number of frames the driver would decode, without decoding them.
     *
     * @return null|array{0: int, 1: int, 2: int} null when the header cannot be read
     */
    protected function measure(string $contents): ?array
    {
        $size = @getimagesizefromstring($contents);

        return $size === false ? null : [$size[0], $size[1], 1];
    }

    /**
     * Decode the given image contents.
     *
     * A small file can describe an image that needs gigabytes once decoded, which would stop the worker
     * and every request it is serving, so the size is read from the header first.
     *
     * @throws ImageException
     */
    protected function decode(string $contents): ImageInterface
    {
        if ($this->maxPixels !== null && ($size = $this->measure($contents)) !== null) {
            $this->ensureWithinPixelLimit(...$size);
        }

        return $this->manager->decode($contents);
    }

    /**
     * Ensure an image of the given size is within the pixel limit.
     *
     * @throws ImageException
     */
    protected function ensureWithinPixelLimit(int $width, int $height, int $frames): void
    {
        if ($this->maxPixels === null) {
            return;
        }

        // Dividing the limit cannot overflow, where multiplying the sizes could.
        if ($width > intdiv(intdiv($this->maxPixels, max($frames, 1)), max($height, 1))) {
            throw new ImageException("The image is larger than the limit of [{$this->maxPixels}] pixels.");
        }
    }

    /**
     * Get the size of the canvas that holds an image once it is rotated.
     *
     * @return array{0: int, 1: int}
     */
    protected function rotatedSize(int $width, int $height, float $angle): array
    {
        $sine = abs(sin(deg2rad($angle)));
        $cosine = abs(cos(deg2rad($angle)));

        return [
            (int) round($width * $cosine + $height * $sine),
            (int) round($width * $sine + $height * $cosine),
        ];
    }

    /**
     * Ensure Intervention Image is installed.
     *
     * @throws ImageException
     */
    public function ensureRequirementsAreMet(): void
    {
        if (! class_exists(ImageManager::class)) {
            throw new ImageException(
                'Intervention Image is required to use this driver. '
                . 'You may install it via: composer require intervention/image:^4.2',
            );
        }
    }

    /**
     * Process the given image contents with the specified pipeline.
     */
    public function process(string $contents, ImagePipeline $pipeline): string
    {
        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        if (! in_array($mimeType, ['image/jpeg', 'image/png', 'image/bmp', 'image/gif', 'image/webp', 'image/avif', 'image/x-avif', 'image/heic', 'image/x-heic', 'image/heif', 'image/jxl', 'image/x-jxl'], true)) {
            throw new ImageException("The image format [{$mimeType}] is not supported.");
        }

        $image = $this->decode($contents);

        foreach ($pipeline->transformations as $transformation) {
            if ($handler = $this->transformationHandlerFor($transformation)) {
                $image = $handler($image, $transformation);

                continue;
            }

            // Scaling never enlarges, so these are the transformations that can ask for a larger image.
            $size = match (true) {
                $transformation instanceof Cover,
                $transformation instanceof Contain,
                $transformation instanceof Crop => [$transformation->width, $transformation->height],
                $transformation instanceof Resize => [
                    $transformation->width ?? $image->width(),
                    $transformation->height ?? $image->height(),
                ],
                $transformation instanceof Rotate => $this->rotatedSize($image->width(), $image->height(), $transformation->angle),
                default => null,
            };

            if ($size !== null) {
                $this->ensureWithinPixelLimit($size[0], $size[1], count($image));
            }

            $image = match (true) {
                $transformation instanceof Orient => $image->orient(),
                $transformation instanceof Cover => $image->cover($transformation->width, $transformation->height),
                $transformation instanceof Contain => $image->contain(
                    $transformation->width,
                    $transformation->height,
                    $this->resolveBackground($image, $transformation->background),
                ),
                $transformation instanceof Crop => $image->crop($transformation->width, $transformation->height, $transformation->x, $transformation->y),
                $transformation instanceof Resize => $image->resize($transformation->width, $transformation->height),
                $transformation instanceof Rotate => $image->rotate(
                    $transformation->angle,
                    $this->resolveBackground($image, $transformation->background),
                ),
                $transformation instanceof Scale => $image->scaleDown($transformation->width, $transformation->height),
                $transformation instanceof Blur => $image->blur($transformation->amount),
                $transformation instanceof Grayscale => $image->grayscale(),
                $transformation instanceof Sharpen => $image->sharpen($transformation->amount),
                $transformation instanceof FlipVertically => $image->flip(Direction::VERTICAL),
                $transformation instanceof FlipHorizontally => $image->flip(Direction::HORIZONTAL),
                default => throw new ImageException('The image transformation [' . $transformation::class . '] is not supported.'),
            };
        }

        $quality = $pipeline->output->quality ?? ImageOutputOptions::DEFAULT_QUALITY;

        try {
            if ($pipeline->output->format !== null) {
                return $image->encode(match ($pipeline->output->format) {
                    'webp' => new WebpEncoder($quality),
                    'jpg', 'jpeg' => new JpegEncoder($quality),
                    'png' => new PngEncoder,
                    'gif' => $this->gifEncoder(),
                    'avif' => new AvifEncoder($quality),
                    'heic' => new HeicEncoder($quality),
                    'jxl' => new JxlEncoder($quality),
                    'bmp' => new BmpEncoder,
                })->toString();
            }

            return $image->encode(match ($image->origin()->mediaType()) {
                'image/gif', 'image/x-gif' => $this->gifEncoder(),
                default => new MediaTypeEncoder(quality: $quality),
            })->toString();
        } finally {
            unset($image);
        }
    }

    /**
     * Create an encoder for GIF output.
     */
    protected function gifEncoder(): GifEncoder
    {
        return new GifEncoder;
    }

    /**
     * Get the dimensions of the given image contents.
     *
     * @return array{0: int, 1: int}
     */
    public function dimensions(string $contents): array
    {
        $image = $this->decode($contents);

        try {
            return [$image->width(), $image->height()];
        } finally {
            unset($image);
        }
    }

    /**
     * Resolve a background color, expanding the "dominant" sentinel when needed.
     */
    protected function resolveBackground(ImageInterface $image, ?string $background): ?string
    {
        return $background === 'dominant'
            ? $this->dominantColorFrom($image)
            : $background;
    }

    /**
     * Get the dominant (average) color of the image as a hex string.
     */
    public function dominantColor(string $contents): string
    {
        $image = $this->decode($contents);

        try {
            return $this->dominantColorFrom($image);
        } finally {
            unset($image);
        }
    }

    /**
     * Sample the dominant color by resizing the image to a single pixel.
     */
    protected function dominantColorFrom(ImageInterface $image): string
    {
        $sample = clone $image;

        try {
            // Interpolation during the 1x1 resize can leave alpha slightly non-opaque, so it's dropped here.
            return substr($sample->resize(1, 1)->colorAt(0, 0)->toHex(true), 0, 7);
        } finally {
            unset($sample);
        }
    }

    /**
     * Register a transformation handler.
     *
     * On a cached driver, the handler persists for the worker lifetime and affects every subsequent image processed by it.
     *
     * @param class-string<Transformation> $transformation
     */
    #[BootOnly(whenShared: true)]
    public function transformUsing(string $transformation, callable $callback): static
    {
        $this->transformationHandlers[$transformation] = $callback;

        return $this;
    }

    /**
     * Get the handler for the given transformation.
     */
    protected function transformationHandlerFor(Transformation $transformation): ?callable
    {
        foreach ($this->transformationHandlers as $class => $handler) {
            if ($transformation instanceof $class) {
                return $handler;
            }
        }

        return null;
    }
}
