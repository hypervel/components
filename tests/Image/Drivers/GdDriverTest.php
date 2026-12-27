<?php

declare(strict_types=1);

namespace Hypervel\Tests\Image\Drivers;

use Hypervel\Contracts\Image\Transformation;
use Hypervel\Http\UploadedFile;
use Hypervel\Image\Drivers\GdDriver;
use Hypervel\Image\ImageException;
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
use Hypervel\Tests\TestCase;
use Intervention\Image\Interfaces\ImageInterface;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;

use function array_slice;
use function file_get_contents;
use function getimagesizefromstring;
use function imagecolorallocate;
use function imagecolorallocatealpha;
use function imagecreatetruecolor;
use function imagefill;
use function imagepng;
use function imagesavealpha;
use function ob_get_clean;
use function ob_start;
use function pack;
use function round;
use function str_repeat;
use function strlen;

#[RequiresPhpExtension('gd')]
class GdDriverTest extends TestCase
{
    public function testProcessesCover(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(200, 200);

        $pipeline = $this->pipeline(new Cover(100, 50));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(100, $width);
        $this->assertSame(50, $height);
    }

    #[RequiresFunction('imagewebp')]
    public function testProcessesOptimizeToWebp(): void
    {
        $driver = new GdDriver;

        $pipeline = $this->pipeline(format: 'webp');

        $result = $driver->process($this->fakeImageContents(), $pipeline);

        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring($result)[2]);
    }

    public function testProcessesOptimizeToJpeg(): void
    {
        $driver = new GdDriver;

        $pipeline = $this->pipeline(format: 'jpg');

        $result = $driver->process($this->fakeImageContents(), $pipeline);

        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($result)[2]);
    }

    public function testProcessesOptimizeToPng(): void
    {
        $driver = new GdDriver;

        $pipeline = $this->pipeline(format: 'png');

        $result = $driver->process($this->fakeImageContents(), $pipeline);

        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($result)[2]);
    }

    public function testProcessesOptimizeToGif(): void
    {
        $driver = new GdDriver;

        $pipeline = $this->pipeline(format: 'gif');

        $result = $driver->process($this->fakeImageContents(), $pipeline);

        $this->assertSame(IMAGETYPE_GIF, getimagesizefromstring($result)[2]);
    }

    #[RequiresFunction('imageavif')]
    public function testProcessesOptimizeToAvif(): void
    {
        $driver = new GdDriver;

        $pipeline = $this->pipeline(format: 'avif');

        $result = $driver->process($this->fakeImageContents(), $pipeline);

        $this->assertSame(IMAGETYPE_AVIF, getimagesizefromstring($result)[2]);
    }

    #[RequiresFunction('imageavif')]
    public function testProcessesAvifInput(): void
    {
        $driver = new GdDriver;
        $contents = $driver->process($this->fakeImageContents(), $this->pipeline(format: 'avif'));

        $result = $driver->process($contents, $this->pipeline(new Cover(50, 25), format: 'jpg'));

        $this->assertSame([50, 25], array_slice(getimagesizefromstring($result), 0, 2));
    }

    public function testProcessesOptimizeToBmp(): void
    {
        $driver = new GdDriver;

        $pipeline = $this->pipeline(format: 'bmp');

        $result = $driver->process($this->fakeImageContents(), $pipeline);

        $this->assertSame(IMAGETYPE_BMP, getimagesizefromstring($result)[2]);
    }

    #[RequiresFunction('imagewebp')]
    public function testProcessesCoverAndOptimizeTogether(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(300, 300);

        $pipeline = $this->pipeline(new Cover(75, 75), format: 'webp');

        $result = $driver->process($contents, $pipeline);

        [$width, $height, $type] = getimagesizefromstring($result);

        $this->assertSame(75, $width);
        $this->assertSame(75, $height);
        $this->assertSame(IMAGETYPE_WEBP, $type);
    }

    public function testProcessesContain(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(400, 200);

        $pipeline = $this->pipeline(new Contain(200, 200, '#ffffff'));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(200, $width);
        $this->assertSame(200, $height);
    }

    public function testProcessesContainWithDominantBackground(): void
    {
        $driver = new GdDriver;
        $contents = $this->solidColorImageContents(255, 0, 0, 400, 200);

        $pipeline = $this->pipeline(new Contain(200, 200, 'dominant'));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(200, $width);
        $this->assertSame(200, $height);
    }

    public function testDominantColorReturnsHexForSolidImage(): void
    {
        $driver = new GdDriver;
        $contents = $this->solidColorImageContents(0, 128, 255);

        $this->assertSame('#0080ff', $driver->dominantColor($contents));
    }

    public function testDominantColorIgnoresAlphaChannel(): void
    {
        $driver = new GdDriver;
        $contents = $this->semiTransparentColorImageContents(0, 128, 255, 128);

        $this->assertSame('#0080ff', $driver->dominantColor($contents));
    }

    public function testProcessesCrop(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(400, 200);

        $pipeline = $this->pipeline(new Crop(100, 50, 10, 20));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(100, $width);
        $this->assertSame(50, $height);
    }

    public function testProcessesResize(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(400, 200);

        $pipeline = $this->pipeline(new Resize(200, 200));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(200, $width);
        $this->assertSame(200, $height);
    }

    public function testProcessesRotate(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 50);

        $pipeline = $this->pipeline(new Rotate(90));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(50, $width);
        $this->assertSame(100, $height);
    }

    public function testProcessesRotateWithDominantBackground(): void
    {
        $driver = new GdDriver;
        $contents = $this->solidColorImageContents(0, 255, 0, 100, 50);

        $pipeline = $this->pipeline(new Rotate(45, 'dominant'));

        $result = $driver->process($contents, $pipeline);

        $this->assertNotEmpty($result);
        $this->assertNotFalse(getimagesizefromstring($result));
    }

    public function testProcessesScale(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(400, 200);

        $pipeline = $this->pipeline(new Scale(200, 200));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(200, $width);
        $this->assertSame(100, $height);
    }

    public function testProcessesScaleWidthOnly(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(400, 200);

        $pipeline = $this->pipeline(new Scale(200, null));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(200, $width);
        $this->assertSame(100, $height);
    }

    public function testProcessesScaleHeightOnly(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(400, 200);

        $pipeline = $this->pipeline(new Scale(null, 100));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(200, $width);
        $this->assertSame(100, $height);
    }

    public function testScaleDoesNotUpscale(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 80);

        $pipeline = $this->pipeline(new Scale(800, 600));

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(100, $width);
        $this->assertSame(80, $height);
    }

    #[RequiresFunction('imagewebp')]
    public function testFormatConversionPreservesDimensions(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(300, 200);

        $pipeline = $this->pipeline(format: 'webp');

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(300, $width);
        $this->assertSame(200, $height);
    }

    public function testQualityPreservesDimensions(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(300, 200);

        $pipeline = $this->pipeline(quality: 50);

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(300, $width);
        $this->assertSame(200, $height);
    }

    public function testProcessesOrient(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $pipeline = $this->pipeline(new Orient);

        $result = $driver->process($contents, $pipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(100, $width);
        $this->assertSame(100, $height);
    }

    public function testProcessesBlur(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $pipeline = $this->pipeline(new Blur(10));

        $result = $driver->process($contents, $pipeline);

        $this->assertNotEmpty($result);
        $this->assertNotSame($contents, $result);
    }

    public function testProcessesGrayscale(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $pipeline = $this->pipeline(new Grayscale);

        $result = $driver->process($contents, $pipeline);

        $this->assertNotEmpty($result);
        $this->assertNotSame($contents, $result);
    }

    public function testProcessesSharpen(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $pipeline = $this->pipeline(new Sharpen(10));

        $result = $driver->process($contents, $pipeline);

        $this->assertNotEmpty($result);
        $this->assertNotSame($contents, $result);
    }

    public function testProcessesFlipVertically(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $pipeline = $this->pipeline(new FlipVertically);

        $result = $driver->process($contents, $pipeline);

        $this->assertNotEmpty($result);
    }

    public function testProcessesFlipHorizontally(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $pipeline = $this->pipeline(new FlipHorizontally);

        $result = $driver->process($contents, $pipeline);

        $this->assertNotEmpty($result);
    }

    public function testProcessesCustomTransformation(): void
    {
        $driver = new GdDriver;
        $transformation = new readonly class implements Transformation {
        };
        $received = null;

        $driver->transformUsing($transformation::class, function (ImageInterface $image, Transformation $transformation) use (&$received) {
            $received = $transformation;

            return $image->scaleDown(50, 50);
        });

        $result = $driver->process($this->fakeImageContents(100, 100), $this->pipeline($transformation));

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame($transformation, $received);
        $this->assertSame(50, $width);
        $this->assertSame(50, $height);
    }

    public function testThrowsForUnsupportedInputFormat(): void
    {
        $driver = new GdDriver;

        $this->expectExceptionObject(new ImageException('The image format [text/plain] is not supported.'));

        $driver->process('not-an-image', new ImagePipeline);
    }

    public function testReturnsImageWithoutOptions(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $result = $driver->process($contents, new ImagePipeline);

        [$width, $height] = getimagesizefromstring($result);

        $this->assertSame(100, $width);
        $this->assertSame(100, $height);
    }

    public function testQualityAffectsFileSize(): void
    {
        $driver = new GdDriver;
        $contents = $this->fakeImageContents(100, 100);

        $lowQuality = $this->pipeline(format: 'jpg', quality: 1);
        $highQuality = $this->pipeline(format: 'jpg', quality: 100);

        $lowResult = $driver->process($contents, $lowQuality);
        $highResult = $driver->process($contents, $highQuality);

        $this->assertLessThan(strlen($highResult), strlen($lowResult));
    }

    public function testEnsureRequirementsPasses(): void
    {
        $this->expectNotToPerformAssertions();

        $driver = new GdDriver;

        $driver->ensureRequirementsAreMet();
    }

    public function testDimensionsReturnsTheDecodedSize(): void
    {
        $driver = new GdDriver;
        $contents = $driver->process($this->fakeImageContents(320, 240), $this->pipeline(new Cover(200, 150), format: 'png'));

        $this->assertSame([200, 150], $driver->dimensions($contents));
    }

    public function testRefusesAnImageOverThePixelLimitBeforeDecodingIt(): void
    {
        $driver = new GdDriver(50_000_000);
        // Only a header, so reaching the decoder would fail with a different error.
        $contents = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNC5', 20_000, 20_000, 8, 2, 0, 0, 0) . pack('N', 0);

        foreach ([
            static fn () => $driver->process($contents, new ImagePipeline),
            static fn () => $driver->dimensions($contents),
            static fn () => $driver->dominantColor($contents),
        ] as $decode) {
            try {
                $decode();
                $this->fail('An image over the pixel limit was decoded.');
            } catch (ImageException $exception) {
                $this->assertSame('The image is larger than the limit of [50000000] pixels.', $exception->getMessage());
            }
        }
    }

    #[TestWith([new Resize(1000, null)])]
    #[TestWith([new Cover(200, 200)])]
    #[TestWith([new Contain(200, 200)])]
    #[TestWith([new Crop(200, 200)])]
    #[TestWith([new Rotate(45)])]
    public function testRefusesToEnlargeAnImagePastThePixelLimit(Transformation $transformation): void
    {
        $driver = new GdDriver(10_000);
        $contents = $this->fakeImageContents(100, 100);

        $this->assertSame([50, 100], $driver->dimensions($driver->process($contents, $this->pipeline(new Resize(50, null)))));
        $this->assertSame([100, 100], $driver->dimensions($driver->process($contents, $this->pipeline(new Rotate(90)))));

        $this->expectException(ImageException::class);
        $this->expectExceptionMessageIs('The image is larger than the limit of [10000] pixels.');

        $driver->process($contents, $this->pipeline($transformation));
    }

    public function testThePixelLimitCountsEveryFrameOfAnAnimation(): void
    {
        $driver = new GdDriver(5);

        $this->assertSame([1, 1], $driver->dimensions($this->animatedGifContents(5)));

        $this->expectException(ImageException::class);
        $this->expectExceptionMessageIs('The image is larger than the limit of [5] pixels.');

        $driver->dimensions($this->animatedGifContents(6));
    }

    /**
     * Build an animated GIF with the given number of one-pixel frames.
     */
    protected function animatedGifContents(int $frames): string
    {
        return "GIF89a\x01\x00\x01\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00"
            . str_repeat("!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00", $frames)
            . ';';
    }

    protected function fakeImageContents(int $width = 100, int $height = 100): string
    {
        $file = UploadedFile::fake()->image('test.jpg', $width, $height);

        return file_get_contents($file->getRealPath());
    }

    protected function solidColorImageContents(int $red, int $green, int $blue, int $width = 100, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, $red, $green, $blue);
        imagefill($image, 0, 0, $color);

        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    protected function semiTransparentColorImageContents(int $red, int $green, int $blue, int $alpha, int $width = 100, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        // GD alpha runs 0 (opaque) to 127 (fully transparent), the inverse of a 0-255 alpha channel.
        $gdAlpha = (int) round((255 - $alpha) / 255 * 127);
        $color = imagecolorallocatealpha($image, $red, $green, $blue, $gdAlpha);
        imagefill($image, 0, 0, $color);

        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    protected function pipeline(?Transformation $transformation = null, ?string $format = null, ?int $quality = null): ImagePipeline
    {
        $pipeline = new ImagePipeline;

        if ($transformation !== null) {
            $pipeline->add($transformation);
        }

        $pipeline->output->format = $format;
        $pipeline->output->quality = $quality;

        return $pipeline;
    }
}
