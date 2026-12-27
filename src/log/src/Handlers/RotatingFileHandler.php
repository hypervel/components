<?php

declare(strict_types=1);

namespace Hypervel\Log\Handlers;

use ErrorException;
use FilesystemIterator;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Log\Handlers\Concerns\PerformsSafeStreamOperations;
use Monolog\Handler\RotatingFileHandler as MonologRotatingFileHandler;
use Monolog\LogRecord;
use Override;
use UnexpectedValueException;

use function array_diff;
use function array_slice;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function fnmatch;
use function is_dir;
use function is_file;
use function is_link;
use function is_writable;
use function preg_match;
use function rmdir;
use function scandir;
use function strcmp;
use function strrpos;
use function strtr;
use function substr;
use function unlink;
use function usort;

class RotatingFileHandler extends MonologRotatingFileHandler
{
    use PerformsSafeStreamOperations;

    /**
     * Close the stream and rotate its files when needed.
     */
    #[Override]
    public function close(): void
    {
        $this->closeStreamSafely();

        if ($this->mustRotate === true) {
            $this->rotate();
        }
    }

    /**
     * Write the record and rotate the log on schedule.
     */
    #[Override]
    protected function write(LogRecord $record): void
    {
        if ($this->mustRotate === null) {
            $this->mustRotate = $this->url === null || ! file_exists($this->url);
        }

        if ($this->nextRotation <= $record->datetime) {
            $this->mustRotate = true;
            $this->close();
        }

        $this->writeStreamSafely($record);

        if ($this->mustRotate === true) {
            $this->close();
        }
    }

    /**
     * Remove expired logs without replacing the error handler shared by other coroutines.
     */
    #[Override]
    protected function rotate(): void
    {
        $this->url = $this->getTimedFilename();
        $this->nextRotation = $this->getNextRotation();
        $this->mustRotate = false;

        if ($this->maxFiles === 0) {
            return;
        }

        try {
            $logFiles = $this->findRotatedFiles();
        } catch (ErrorException $warning) {
            $this->handleStreamWarning($warning);
            return;
        }

        if ($this->maxFiles >= count($logFiles)) {
            return;
        }

        usort($logFiles, static fn (string $left, string $right): int => strcmp($right, $left));

        $basePath = dirname($this->filename);

        foreach (array_slice($logFiles, $this->maxFiles) as $file) {
            if (! is_writable($file)) {
                continue;
            }

            try {
                $deleted = unlink($file);
            } catch (ErrorException $warning) {
                $deleted = $this->handleStreamWarning($warning);
            }

            if (! $deleted) {
                continue;
            }

            $directory = dirname($file);

            while ($directory !== $basePath) {
                try {
                    $entries = scandir($directory);
                } catch (ErrorException $warning) {
                    $entries = $this->handleStreamWarning($warning);
                }

                if ($entries === false || count(array_diff($entries, ['.', '..'])) > 0) {
                    break;
                }

                try {
                    $removed = rmdir($directory);
                } catch (ErrorException $warning) {
                    $removed = $this->handleStreamWarning($warning);
                }

                if (! $removed) {
                    break;
                }

                $directory = dirname($directory);
            }
        }
    }

    /**
     * Find rotated files without swallowing cancellation from a stream wrapper.
     *
     * Monolog's nested iterator uses CATCH_GET_CHILD, which suppresses cancellation along with directory errors.
     */
    #[Override]
    protected function findRotatedFiles(): array
    {
        $pattern = $this->getGlobPattern();
        // Monolog quotes literal [, * and ? as bracket expressions in the directory prefix.
        $slashPosition = preg_match('{^(?:[^*?\[]|\[[*?\[]\])+}', $pattern, $literalPrefix) === 1
            ? strrpos($literalPrefix[0], '/')
            : false;
        $directory = $slashPosition === false ? './' : strtr(substr($pattern, 0, $slashPosition + 1), ['[[]' => '[', '[*]' => '*', '[?]' => '?']);
        $relativePattern = $slashPosition === false ? $pattern : substr($pattern, $slashPosition + 1);

        $files = [];
        $this->collectRotatedFiles($directory, $relativePattern, $files);

        return $files;
    }

    /**
     * Descend through directories matching each segment of the rotation pattern.
     *
     * @param list<string> $files
     */
    private function collectRotatedFiles(string $directory, string $pattern, array &$files): void
    {
        $segments = explode('/', $pattern, 2);
        $segment = $segments[0];
        $remaining = $segments[1] ?? null;

        try {
            $entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_SELF);

            /** @var FilesystemIterator $entry */
            foreach ($entries as $entry) {
                $name = $entry->getFilename();
                if (! fnmatch($segment, $name, FNM_NOESCAPE)) {
                    continue;
                }

                $path = $directory . $name;
                if ($remaining === null) {
                    if (is_file($path)) {
                        $files[] = $path;
                    }
                } elseif (! is_link($path) && is_dir($path)) {
                    $this->collectRotatedFiles($path . '/', $remaining, $files);
                }
            }
        } catch (ErrorException|UnexpectedValueException $exception) {
            // Skip unreadable directories, but propagate cancellation from stream wrappers.
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }
        }
    }
}
