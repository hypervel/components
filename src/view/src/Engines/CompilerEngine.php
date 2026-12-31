<?php

declare(strict_types=1);

namespace Hypervel\View\Engines;

use Error;
use ErrorException;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\RecordNotFoundException;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\View\Compilers\CompilerInterface;
use Hypervel\View\ViewException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function array_pop;
use function realpath;
use function str_starts_with;

class CompilerEngine extends PhpEngine
{
    /**
     * The context key for a stack of the compiled template path.
     */
    public const string COMPILED_PATH_CONTEXT_KEY = '__view.compiled_path';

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
        $this->pushCompiledPath($path);

        try {
            $compiled = $this->compiler->getCompiledPath($path);

            // One source can have separate compiled files for different echo formats.
            if (! isset($this->compiledOrNotExpired[$compiled])) {
                if ($this->compiler->isExpired($path)) {
                    $this->compiler->compile($path);
                } else {
                    $this->compiledOrNotExpired[$compiled] = true;
                }
            }

            try {
                return $this->evaluatePath($compiled, $data);
            } catch (ViewException $exception) {
                // Replaying a template that started running would repeat its side effects.
                if (! isset($this->compiledOrNotExpired[$compiled]) || ! $this->failedToLoadCompiledView($exception->getPrevious(), $compiled)) {
                    throw $exception;
                }

                unset($this->compiledOrNotExpired[$compiled]);
                $this->compiler->compile($path);

                return $this->evaluatePath($compiled, $data);
            }
        } finally {
            $this->popCompiledPath();
        }
    }

    private function failedToLoadCompiledView(?Throwable $cause, string $compiled): bool
    {
        return match (true) {
            $cause instanceof FileNotFoundException => $cause->getMessage() === "File does not exist at path {$compiled}.",
            $cause instanceof ErrorException => $cause->getMessage() === "require({$compiled}): Failed to open stream: No such file or directory",
            $cause instanceof Error => str_starts_with($cause->getMessage(), "Failed opening required '{$compiled}'"),
            default => false,
        };
    }

    /**
     * Push a compiled view path onto the stack.
     */
    protected function pushCompiledPath(string $path): void
    {
        $stack = CoroutineContext::get(static::COMPILED_PATH_CONTEXT_KEY, []);
        $stack[] = $path;
        CoroutineContext::set(static::COMPILED_PATH_CONTEXT_KEY, $stack);
    }

    /**
     * Pop the current compiled view path from the stack.
     */
    protected function popCompiledPath(): void
    {
        $stack = CoroutineContext::get(static::COMPILED_PATH_CONTEXT_KEY, []);
        array_pop($stack);
        CoroutineContext::set(static::COMPILED_PATH_CONTEXT_KEY, $stack);
    }

    /**
     * Handle a view exception.
     *
     * @throws Throwable
     */
    protected function handleViewException(Throwable $e, int $obLevel): void
    {
        if (Coroutine::causedByCancellation($e)
            || $e instanceof HttpException
            || $e instanceof HttpResponseException
            || $e instanceof RecordNotFoundException
            || $e instanceof RecordsNotFoundException
        ) {
            parent::handleViewException($e, $obLevel);
        }

        $e = new ViewException($this->getMessage($e), 0, 1, $e->getFile(), $e->getLine(), $e);

        parent::handleViewException($e, $obLevel);
    }

    /**
     * Get the exception message for an exception.
     */
    protected function getMessage(Throwable $e): string
    {
        /** @var non-empty-list<string> $stack */
        $stack = CoroutineContext::get(static::COMPILED_PATH_CONTEXT_KEY, []);

        return $e->getMessage() . ' (View: ' . realpath(last($stack)) . ')';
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
