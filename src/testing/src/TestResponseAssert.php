<?php

declare(strict_types=1);

namespace Hypervel\Testing;

use Hypervel\Http\RedirectResponse;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use Hypervel\Support\ViewErrorBag;
use PHPUnit\Framework\ExpectationFailedException;
use ReflectionProperty;
use Throwable;

use function implode;
use function is_string;
use function json_encode;
use function str_contains;
use function strtolower;
use function trim;

/**
 * @mixin Assert
 */
class TestResponseAssert
{
    /**
     * Create a new TestResponse assertion helper.
     *
     * @param TestResponse<*> $response
     */
    private function __construct(protected TestResponse $response)
    {
    }

    /**
     * Create a new TestResponse assertion helper.
     *
     * @param TestResponse<*> $response
     */
    public static function withResponse(TestResponse $response): self
    {
        return new static($response);
    }

    /**
     * Pass method calls to the Assert class and decorate the exception message.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @throws ExpectationFailedException
     */
    public function __call(string $name, array $arguments): void
    {
        try {
            Assert::$name(...$arguments);
        } catch (ExpectationFailedException $e) { // @phpstan-ignore catch.neverThrown (dynamic call)
            throw $this->injectResponseContext($e);
        }
    }

    /**
     * Pass static method calls to the Assert class.
     *
     * @param array<array-key, mixed> $arguments
     *
     * @throws ExpectationFailedException
     */
    public static function __callStatic(string $name, array $arguments): void
    {
        Assert::$name(...$arguments);
    }

    /**
     * Inject additional context from the response into the exception message.
     */
    protected function injectResponseContext(ExpectationFailedException $exception): ExpectationFailedException
    {
        $lastException = $this->response->exceptions->last();

        if ($lastException instanceof Throwable || (is_string($lastException) && $lastException !== '')) {
            return $this->appendExceptionToException($lastException, $exception);
        }

        if ($this->response->baseResponse instanceof RedirectResponse) {
            $errors = $this->response->baseResponse->getSession()?->get('errors');
            if ($errors instanceof ViewErrorBag) {
                return $this->appendErrorsToException($errors->all(), $exception);
            }
        }

        if (strtolower(trim(Str::before((string) $this->response->baseResponse->headers->get('Content-Type'), ';'))) === 'application/json') {
            $content = $this->response->baseResponse->getContent();

            if (is_string($content)) {
                $testJson = new AssertableJsonString($content);

                if (isset($testJson['errors'])) {
                    return $this->appendErrorsToException($testJson->json(), $exception, true);
                }
            }
        }

        return $exception;
    }

    /**
     * Append an exception to the message of another exception.
     */
    protected function appendExceptionToException(Throwable|string $exceptionToAppend, ExpectationFailedException $exception): ExpectationFailedException
    {
        $exceptionMessage = is_string($exceptionToAppend)
            ? $exceptionToAppend
            : $exceptionToAppend->getMessage();

        $exceptionToAppend = (string) $exceptionToAppend;

        $message = <<<"EOF"
            The following exception occurred during the last request:

            {$exceptionToAppend}

            ----------------------------------------------------------------------------------

            {$exceptionMessage}
            EOF;

        return $this->appendMessageToException($message, $exception);
    }

    /**
     * Append errors to an exception message.
     *
     * @param array<array-key, mixed> $errors
     */
    protected function appendErrorsToException(array $errors, ExpectationFailedException $exception, bool $json = false): ExpectationFailedException
    {
        $errors = $json
            ? json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : implode(PHP_EOL, Arr::flatten($errors));

        // JSON error messages may already contain the errors, so we shouldn't duplicate them...
        if ($errors === false || str_contains($exception->getMessage(), $errors)) {
            return $exception;
        }

        $message = <<<"EOF"
            The following errors occurred during the last request:

            {$errors}
            EOF;

        return $this->appendMessageToException($message, $exception);
    }

    /**
     * Append a message to an exception.
     */
    protected function appendMessageToException(string $message, ExpectationFailedException $exception): ExpectationFailedException
    {
        $property = new ReflectionProperty($exception, 'message');

        $property->setValue(
            $exception,
            $exception->getMessage() . PHP_EOL . PHP_EOL . $message . PHP_EOL
        );

        return $exception;
    }
}
