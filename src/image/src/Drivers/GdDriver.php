<?php

declare(strict_types=1);

namespace Hypervel\Image\Drivers;

use Hypervel\Coroutine\Coroutine;
use Intervention\Image\Drivers\Gd\Driver as InterventionGdDriver;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Swoole\Process;

use function array_all;
use function file_get_contents;
use function hexdec;
use function imagecreatetruecolor;
use function imagegif;
use function ord;
use function pcntl_sigprocmask;
use function preg_match_all;
use function str_starts_with;
use function strlen;

class GdDriver extends InterventionDriver
{
    /**
     * Indicates if GD's GIF threads, which last for the life of the process, have started.
     */
    protected static bool $gifThreadsStarted = false;

    /**
     * Create the underlying Intervention image manager.
     */
    protected function createManager(): ImageManagerInterface
    {
        return ImageManager::usingDriver(InterventionGdDriver::class);
    }

    /**
     * Read the width, height and number of frames the driver would decode, without decoding them.
     */
    protected function measure(string $contents): ?array
    {
        $size = parent::measure($contents);

        // GD decodes every frame of a GIF and one frame of any other format.
        if ($size !== null && str_starts_with($contents, 'GIF8')) {
            $size[2] = $this->countGifFrames($contents);
        }

        return $size;
    }

    /**
     * Count the frames of a GIF by walking its blocks, without decompressing any of them.
     */
    protected function countGifFrames(string $contents): int
    {
        $length = strlen($contents);
        $frames = 0;

        // The header and screen descriptor are 13 bytes, followed by an optional global color table.
        $offset = 13 + $this->gifColorTableLength($contents[10] ?? "\0");

        while ($offset < $length) {
            $block = $contents[$offset++];

            if ($block === ',') {
                // An image descriptor: 9 bytes, an optional local color table and the code size byte.
                ++$frames;
                $offset += 10 + $this->gifColorTableLength($contents[$offset + 8] ?? "\0");
            } elseif ($block === '!') {
                // An extension: its label byte.
                ++$offset;
            } else {
                break;
            }

            // Both are followed by data blocks that each start with their length and end with a zero.
            while ($offset < $length && ($size = ord($contents[$offset])) !== 0) {
                $offset += $size + 1;
            }

            ++$offset;
        }

        return $frames;
    }

    /**
     * Get the length of the color table a GIF's packed byte announces.
     */
    protected function gifColorTableLength(string $packed): int
    {
        $packed = ord($packed);

        return ($packed & 0x80) !== 0 ? 3 << (($packed & 0x07) + 1) : 0;
    }

    /**
     * Create an encoder for GIF output.
     */
    protected function gifEncoder(): GifEncoder
    {
        if (! static::$gifThreadsStarted) {
            $this->startGifThreads();
        }

        return parent::gifEncoder();
    }

    /**
     * Start GD's GIF threads while SIGCHLD is blocked.
     *
     * GD builds with libimagequant start threads the first time they encode a truecolor image as a GIF. New
     * threads copy the current signal mask, so if SIGCHLD is not blocked yet, one of them can take the signal
     * from Swoole and leave a coroutine waiting forever for a child process that has already exited.
     *
     * @TODO: Remove once Swoole receives SIGCHLD when other threads leave it unblocked.
     * @see https://github.com/swoole/swoole-src/pull/6552
     */
    protected function startGifThreads(): void
    {
        if (! Coroutine::inCoroutine()) {
            pcntl_sigprocmask(SIG_BLOCK, [SIGCHLD], $previousSignals);

            try {
                $this->encodeBlankGif();
            } finally {
                pcntl_sigprocmask(SIG_SETMASK, $previousSignals);
            }
        } elseif ($this->childSignalIsUnclaimed() && $this->holdChildSignal()) {
            try {
                $this->encodeBlankGif();
            } finally {
                Process::signal(SIGCHLD, null);
            }
        }

        // Reading the signal state can yield, so concurrent first GIFs must not skip this step until it is done.
        static::$gifThreadsStarted = true;
    }

    /**
     * Determine if nothing in the process blocks, ignores or handles SIGCHLD.
     *
     * Holding the signal would replace an existing callback, and releasing it would not restore that callback.
     */
    protected function childSignalIsUnclaimed(): bool
    {
        // Settings such as open_basedir can forbid this read, which leaves the owner unknown.
        $status = (string) @file_get_contents('/proc/self/status');

        if (preg_match_all('/^Sig(?:Blk|Ign|Cgt):\s+[[:xdigit:]]*([[:xdigit:]]{8})$/m', $status, $matches) !== 3) {
            return false;
        }

        return array_all(
            $matches[1],
            static fn (string $signals): bool => (((int) hexdec($signals) >> (SIGCHLD - 1)) & 1) === 0,
        );
    }

    /**
     * Block SIGCHLD through Swoole, which disables PCNTL's signal functions in coroutines.
     */
    protected function holdChildSignal(): bool
    {
        // Swoole refuses with a warning when a child wait has just claimed the signal, which also blocks it.
        return @Process::signal(SIGCHLD, static function (): void {
        });
    }

    /**
     * Encode the smallest image that makes GD start its GIF threads.
     */
    protected function encodeBlankGif(): void
    {
        imagegif(imagecreatetruecolor(1, 1), 'php://memory');
    }
}
