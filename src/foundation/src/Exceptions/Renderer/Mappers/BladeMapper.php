<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Exceptions\Renderer\Mappers;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\Compilers\ComponentTagCompiler;
use Hypervel\View\ViewException;
use RuntimeException;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Throwable;

use function count;
use function explode;
use function is_file;
use function ltrim;
use function min;
use function preg_last_error_msg;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function realpath;
use function rtrim;
use function str_starts_with;
use function substr;
use function substr_count;

/*
 * This file contains parts of https://github.com/spatie/laravel-ignition.
 *
 * (c) Spatie <info@spatie.be>
 *
 * For the full copyright and license information, please review its LICENSE:
 *
 * The MIT License (MIT)
 *
 * Copyright (c) Spatie <info@spatie.be>
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */

class BladeMapper
{
    /**
     * Create a new Blade mapper instance.
     */
    public function __construct(
        protected BladeCompiler $bladeCompiler,
    ) {
    }

    /**
     * Map cached view paths to their original paths.
     */
    public function map(FlattenException $exception): FlattenException
    {
        while ($exception->getClass() === ViewException::class) {
            if (($previous = $exception->getPrevious()) === null) {
                break;
            }

            $exception = $previous;
        }

        $trace = (new Collection($exception->getTrace()))
            ->map(function ($frame) {
                if ($originalPath = $this->findCompiledView((string) Arr::get($frame, 'file', ''))) {
                    $frame['file'] = $originalPath;
                    $frame['line'] = $this->detectLineNumber($frame['file'], $frame['line']);
                }

                return $frame;
            })->toArray();

        return tap($exception, fn () => (fn () => $this->trace = $trace)->call($exception));
    }

    /**
     * Find the compiled view file for the given compiled path.
     */
    public function findCompiledView(string $compiledPath): ?string
    {
        // Frames contain resolved paths, even when the configured cache directory is a symlink.
        $directory = config()->string('view.compiled');
        $directory = realpath($directory) ?: $directory;

        if (! str_starts_with($compiledPath, rtrim($directory, '/') . DIRECTORY_SEPARATOR)) {
            return null;
        }

        // Rendering has unwound by now and the active echo format may differ,
        // so read the source path recorded in the compiled file's footer.
        $contents = @file_get_contents($compiledPath);

        // The compiler writes the footer last; a template can contain the same text.
        if ($contents === false || ! preg_match('/.*\/\*\*PATH\s(.*)\sENDPATH/s', $contents, $matches)) {
            return null;
        }

        return is_file($matches[1]) ? $matches[1] : null;
    }

    /**
     * Detect the line number in the original blade file.
     */
    public function detectLineNumber(string $filename, int $compiledLineNumber): int
    {
        $source = @file_get_contents($filename);

        if ($source === false) {
            return $compiledLineNumber;
        }

        $map = $this->compileSourcemap($source);

        return $this->findClosestLineNumberMapping($map, $compiledLineNumber);
    }

    /**
     * Compile the source map for the given blade file.
     */
    protected function compileSourcemap(string $value): string
    {
        try {
            return $this->trimEmptyLines($this->bladeCompiler->compileString($this->addLineNumbers($value)));
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            report($e);

            return $value;
        }
    }

    private function addLineNumbers(string $value): string
    {
        // Match whole tags so markers never split a component's attributes.
        $pattern = '~<' . ComponentTagCompiler::TAG_PATTERN . '
            | @?(?:\{!!.+?!!\}|\{\{\{.+?\}\}\}|\{\{.+?\}\})
            | \B@@?\w+(?:::\w+)?[ \t]*(?<expression>\((?:[^()]++|(?&expression))*\))?
            ~xs';

        if (preg_match_all($pattern, $value, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw new RuntimeException(preg_last_error_msg());
        }

        $line = 1;
        $previous = 0;
        $result = '';
        foreach ($matches[0] as [, $offset]) {
            $part = substr($value, $previous, $offset - $previous);
            $line += substr_count($part, "\n");
            $result .= $part . "|---LINE:{$line}---|";
            $previous = $offset;
        }

        return $result . substr($value, $previous);
    }

    /**
     * Trim empty lines from the given value.
     */
    protected function trimEmptyLines(string $value): string
    {
        $value = preg_replace('/^\|---LINE:([0-9]+)---\|$/m', '', $value);

        return ltrim((string) $value, PHP_EOL);
    }

    /**
     * Find the closest line number mapping in the given source map.
     */
    protected function findClosestLineNumberMapping(string $map, int $compiledLineNumber): int
    {
        $map = explode("\n", $map);

        $maxDistance = 20;

        $pattern = '/\|---LINE:(?P<line>[0-9]+)---\|/m';

        $lineNumberToCheck = $compiledLineNumber - 1;

        while (true) {
            if ($lineNumberToCheck < $compiledLineNumber - $maxDistance) {
                return min($compiledLineNumber, count($map));
            }

            if (preg_match($pattern, $map[$lineNumberToCheck] ?? '', $matches)) {
                return (int) $matches['line'];
            }

            --$lineNumberToCheck;
        }
    }
}
