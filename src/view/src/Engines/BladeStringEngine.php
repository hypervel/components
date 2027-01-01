<?php

declare(strict_types=1);

namespace Hypervel\View\Engines;

use Hypervel\Contracts\View\Engine;
use Hypervel\View\Compilers\BladeCompiler;
use Hypervel\View\ViewException;
use Throwable;

use function extract;
use function ltrim;
use function ob_end_clean;
use function ob_get_clean;
use function ob_get_level;
use function ob_start;

/** @internal */
final readonly class BladeStringEngine implements Engine
{
    public function __construct(
        private BladeCompiler $compiler,
        private string $template,
    ) {
    }

    public function get(string $path, array $data = []): string
    {
        $compiled = $this->compiler->transformTemplate($this->template, $path);
        $level = ob_get_level();
        ob_start();

        try {
            self::evaluate($compiled, $data);
        } catch (Throwable $exception) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            throw ViewException::forView($exception, $path);
        }

        // @phpstan-ignore argument.type (the buffer opened above is still active)
        return ltrim(ob_get_clean());
    }

    /**
     * Blade excludes these two variable names when passing data to includes.
     *
     * @param array<string, mixed> $__data
     */
    private static function evaluate(string $__path, array $__data): void
    {
        extract($__data, EXTR_SKIP);
        eval('?>' . $__path);
    }
}
