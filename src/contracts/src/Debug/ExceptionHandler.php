<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Debug;

use Hypervel\Http\Request;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

interface ExceptionHandler
{
    /**
     * Report or log an exception.
     *
     * @param array<array-key, mixed> $context
     * @param null|LogLevel::* $level
     *
     * @throws Throwable
     */
    public function report(Throwable $e, array $context = [], ?string $level = null): void;

    /**
     * Determine if the exception should be reported.
     */
    public function shouldReport(Throwable $e): bool;

    /**
     * Render an exception into an HTTP response.
     *
     * @throws Throwable
     */
    public function render(Request $request, Throwable $e): Response;

    /**
     * Render an exception to the console.
     */
    public function renderForConsole(OutputInterface $output, Throwable $e): void;

    /**
     * Determine if a given exception is being reported.
     */
    public function isReporting(Throwable $e): bool;

    /**
     * Create the complete logging context for an exception.
     *
     * @return array<array-key, mixed>
     */
    public function contextForException(Throwable $e): array;

    /**
     * Create the context for an exception.
     *
     * @return array<array-key, mixed>
     */
    public function buildContextForException(Throwable $e): array;

    /**
     * Register a callback to be called after an HTTP error response is rendered.
     *
     * @param callable(Response, Throwable, Request): mixed $callback
     */
    public function afterResponse(callable $callback): void;

    // Unlike Laravel, this is required so wrapping handlers, such as the exception fake, keep the retry policy.
    /**
     * Determine if jobs should stop retrying for the given exception.
     */
    public function shouldStopRetries(Throwable $e): bool;
}
