<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Throwable;

use function explode;
use function file_get_contents;
use function max;

class ExceptionContext
{
    /**
     * Get the exception code context for the given exception.
     *
     * @return array<int, string>
     */
    public static function get(Throwable $exception): array
    {
        return static::getEvalContext($exception)
            ?? static::getFileContext($exception);
    }

    /**
     * Get the exception code context when eval() failed.
     *
     * @return null|array<int, string>
     */
    protected static function getEvalContext(Throwable $exception): ?array
    {
        if (Str::contains($exception->getFile(), "eval()'d code")) {
            return [
                $exception->getLine() => "eval()'d code",
            ];
        }

        return null;
    }

    /**
     * Get the exception code context from a file.
     *
     * @return array<int, string>
     */
    protected static function getFileContext(Throwable $exception): array
    {
        $contents = @file_get_contents($exception->getFile());

        if ($contents === false) {
            return [];
        }

        // A negative offset would slice from the end of the file.
        return Collection::make(explode("\n", $contents))
            ->slice(max($exception->getLine() - 10, 0), 20)
            ->mapWithKeys(function ($value, $key) {
                return [$key + 1 => $value];
            })->all();
    }
}
