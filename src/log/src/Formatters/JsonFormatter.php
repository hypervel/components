<?php

declare(strict_types=1);

namespace Hypervel\Log\Formatters;

use Hypervel\Container\Container;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Redactor;
use Monolog\Formatter\JsonFormatter as MonologJsonFormatter;
use Override;
use Throwable;

use function array_replace;
use function is_array;
use function method_exists;

class JsonFormatter extends MonologJsonFormatter
{
    /**
     * Normalize the given exception, including its context.
     */
    #[Override]
    protected function normalizeException(Throwable $e, int $depth = 0): array
    {
        $response = parent::normalizeException($e, $depth);

        // Don't run application callbacks for context that Monolog will truncate.
        if ($depth >= $this->maxNormalizeDepth) {
            return $response;
        }

        try {
            $handler = Container::getInstance()->make(ExceptionHandler::class);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return array_replace($this->getExceptionContext($e, $depth), $response);
        }

        // Active reports already carry this context at record level.
        if ($handler->isReporting($e)) {
            return $response;
        }

        $context = Container::getInstance()->make(Redactor::class)->fields($handler->buildContextForException($e));
        $context = $this->normalize($context, $depth + 1);

        // @phpstan-ignore return.type (the handler's exception context is merged into the result)
        return is_array($context) ? array_replace($context, $response) : $response;
    }

    /**
     * Extract the context from the exception if available.
     *
     * @return array<array-key, mixed>
     */
    protected function getExceptionContext(Throwable $e, int $depth): array
    {
        if (! method_exists($e, 'context')) {
            return [];
        }

        try {
            $context = Container::getInstance()->make(Redactor::class)->snapshot($e->context());
            $exceptionContext = $this->normalize($context, $depth + 1);
        } catch (Throwable $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return [];
        }

        return is_array($exceptionContext) ? $exceptionContext : [];
    }
}
