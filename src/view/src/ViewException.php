<?php

declare(strict_types=1);

namespace Hypervel\View;

use ErrorException;
use Hypervel\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\RecordNotFoundException;
use Hypervel\Database\RecordsNotFoundException;
use Hypervel\Http\Exceptions\HttpResponseException;
use Hypervel\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function is_callable;
use function method_exists;

class ViewException extends ErrorException
{
    /** @internal */
    public static function forView(Throwable $e, string $source): Throwable
    {
        if (Coroutine::causedByCancellation($e)
            || $e instanceof HttpException
            || $e instanceof HttpResponseException
            || $e instanceof RecordNotFoundException
            || $e instanceof RecordsNotFoundException
        ) {
            return $e;
        }

        return new self($e->getMessage() . ' (View: ' . $source . ')', 0, 1, $e->getFile(), $e->getLine(), $e);
    }

    /**
     * Report the exception.
     */
    public function report(): ?bool
    {
        $exception = $this->getPrevious();

        if (is_callable($reportCallable = [$exception, 'report'])) {
            return Container::getInstance()->call($reportCallable);
        }

        return false;
    }

    /**
     * Render the exception into an HTTP response.
     */
    public function render(Request $request): mixed
    {
        $exception = $this->getPrevious();

        if ($exception && method_exists($exception, 'render')) {
            return $exception->render($request);
        }

        return null;
    }
}
