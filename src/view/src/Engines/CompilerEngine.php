<?php

declare(strict_types=1);

namespace Hypervel\View\Engines;

use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\RecordNotFoundException;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Support\Stringable;
use Hypervel\View\Compilers\CompilerInterface;
use Hypervel\View\ViewException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function array_pop;
use function realpath;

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
    protected static array $compiledOrNotExpired = [];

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

            // If this given view has expired, which means it has simply been edited since
            // it was last compiled, we will re-compile the views so we can evaluate a
            // fresh copy of the view. We'll pass the compiler the path of the view.
            // One source can have separate compiled files for different echo formats.
            if (! isset(static::$compiledOrNotExpired[$compiled])) {
                if ($this->compiler->isExpired($path)) {
                    $this->compiler->compile($path);
                } else {
                    static::$compiledOrNotExpired[$compiled] = true;
                }
            }

            // Once we have the path to the compiled file, we will evaluate the paths with
            // typical PHP just like any other templates. We also keep a stack of views
            // which have been rendered for right exception messages to be generated.
            try {
                return $this->evaluatePath($compiled, $data);
            } catch (ViewException $e) {
                if ((new Stringable($e->getMessage()))->doesntContain(['No such file or directory', 'File does not exist at path'])) {
                    throw $e;
                }

                if (! isset(static::$compiledOrNotExpired[$compiled])) {
                    throw $e;
                }

                $this->compiler->compile($path);

                return $this->evaluatePath($compiled, $data);
            }
        } finally {
            $this->popCompiledPath();
        }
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

    /**
     * Clear the cache of compiled view paths verified as not expired.
     *
     * Clears the worker-wide compile-check cache shared by every coroutine;
     * concurrent compilations may re-check disk redundantly. The view:clear
     * command owns runtime invalidation.
     */
    public static function forgetCompiledOrNotExpired(): void
    {
        static::$compiledOrNotExpired = [];
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::forgetCompiledOrNotExpired();
    }
}
