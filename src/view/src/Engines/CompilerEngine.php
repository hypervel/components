<?php

declare(strict_types=1);

namespace Hypervel\View\Engines;

use Error;
use ErrorException;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\View\Compilers\CompilerInterface;
use Hypervel\View\ViewException;
use Throwable;

use function realpath;
use function str_starts_with;

class CompilerEngine extends PhpEngine
{
    /**
     * The compiled view paths verified as not expired.
     *
     * @var array<string, true>
     */
    private array $compiledOrNotExpired = [];

    /**
     * Create a new compiler engine instance.
     */
    public function __construct(
        protected CompilerInterface $compiler,
        ?Filesystem $files = null
    ) {
        parent::__construct($files ?: new Filesystem);
    }

    /**
     * Get the evaluated contents of the view.
     *
     * @throws ViewException
     */
    public function get(string $path, array $data = []): string
    {
        $compiled = $this->compiler->getCompiledPath($path);

        // One source can have separate compiled files for different echo formats.
        if (! isset($this->compiledOrNotExpired[$compiled])) {
            if ($this->compiler->isExpired($path)) {
                $this->compiler->compile($path);
            } else {
                $this->compiledOrNotExpired[$compiled] = true;
            }
        }

        for ($attempt = 0;; ++$attempt) {
            try {
                return $this->evaluatePath($compiled, $data);
            } catch (Throwable $exception) {
                // Replaying a template that started running would repeat its side effects.
                if ($attempt > 0
                    || ! isset($this->compiledOrNotExpired[$compiled])
                    || ! $this->failedToLoadCompiledView($exception, $compiled)
                ) {
                    throw ViewException::forView($exception, realpath($path) ?: $path);
                }

                unset($this->compiledOrNotExpired[$compiled]);
                $this->compiler->compile($path);
            }
        }
    }

    private function failedToLoadCompiledView(Throwable $cause, string $compiled): bool
    {
        return match (true) {
            $cause instanceof FileNotFoundException => $cause->getMessage() === "File does not exist at path {$compiled}.",
            $cause instanceof ErrorException => $cause->getMessage() === "require({$compiled}): Failed to open stream: No such file or directory",
            $cause instanceof Error => str_starts_with($cause->getMessage(), "Failed opening required '{$compiled}'"),
            default => false,
        };
    }

    /**
     * Get the compiler implementation.
     */
    public function getCompiler(): CompilerInterface
    {
        return $this->compiler;
    }

    public function forgetCompiledOrNotExpired(): void
    {
        $this->compiledOrNotExpired = [];
    }
}
